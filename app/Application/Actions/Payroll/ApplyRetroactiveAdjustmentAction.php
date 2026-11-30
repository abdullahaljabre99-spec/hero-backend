<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Enums\RetroactiveAdjustmentStatus;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Exceptions\RetroactiveAdjustmentException;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Payroll\Services\ExchangeRateService;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * ADR-29: writes an `assigned` retroactive adjustment into its target
 * OPEN period as one traceable payroll_line (source_type
 * `retroactive_adjustment`, source_id = the adjustment) and folds it into
 * the employee record's totals — same totals discipline as
 * CreateManualPayrollAdjustmentAction. Atomic and idempotent: the
 * adjustment row is re-read under lock inside the transaction, and an
 * applied adjustment can never be applied again. The original closed
 * period/records are never touched.
 */
class ApplyRetroactiveAdjustmentAction
{
    public function __construct(
        private readonly ExchangeRateService $exchangeRateService,
    ) {}

    /**
     * @throws RetroactiveAdjustmentException
     * @throws PayrollValidationException
     */
    public function execute(RetroactiveAdjustment $adjustment): RetroactiveAdjustment
    {
        return DB::transaction(function () use ($adjustment) {
            /** @var RetroactiveAdjustment $locked */
            $locked = RetroactiveAdjustment::forCompany($adjustment->company_id)
                ->whereKey($adjustment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === RetroactiveAdjustmentStatus::Applied) {
                throw RetroactiveAdjustmentException::alreadyApplied();
            }

            if ($locked->status !== RetroactiveAdjustmentStatus::Assigned || $locked->target_open_period_id === null) {
                throw RetroactiveAdjustmentException::invalidState('assigned', $locked->status->value);
            }

            /** @var PayrollPeriod $target */
            $target = PayrollPeriod::forCompany($locked->company_id)
                ->whereKey($locked->target_open_period_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Existing lock semantics respected, not bypassed: only a
            // plainly open period may receive an adjustment.
            if ($target->status !== PayrollPeriodStatus::Open) {
                throw RetroactiveAdjustmentException::targetPeriodNotOpen();
            }

            $record = PayrollEmployeeRecord::forCompany($locked->company_id)
                ->where('payroll_period_id', $target->id)
                ->where('employee_id', $locked->employee_id)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                $record = PayrollEmployeeRecord::create([
                    'company_id' => $locked->company_id,
                    'payroll_period_id' => $target->id,
                    'employee_id' => $locked->employee_id,
                    'currency' => $target->currency,
                    'base_salary_amount' => 0,
                    'allowances_total' => 0,
                    'overtime_total' => 0,
                    'incentives_total' => 0,
                    'commissions_total' => 0,
                    'other_additions_total' => 0,
                    'deductions_total' => 0,
                    'advances_total' => 0,
                    'loans_total' => 0,
                    'gross_amount' => 0,
                    'net_amount' => 0,
                    'calculation_version' => 0,
                    'status' => 'pending',
                ])->fresh();
            }

            // Second, storage-level guard against double application.
            $alreadyLine = PayrollLine::forCompany($locked->company_id)
                ->where('payroll_employee_record_id', $record->id)
                ->where('source_type', PayrollLineSourceType::RETROACTIVE_ADJUSTMENT)
                ->where('source_id', $locked->id)
                ->exists();

            if ($alreadyLine) {
                throw RetroactiveAdjustmentException::alreadyApplied();
            }

            $amount = Money::round((string) $locked->amount);
            if (strtoupper((string) $locked->currency) === strtoupper((string) $target->currency)) {
                $inPeriodCurrency = $amount;
                $exchangeRate = '1';
                $exchangeRateSource = 'same_currency';
            } else {
                $conversion = $this->exchangeRateService->resolve(
                    $locked->company_id,
                    $locked->currency,
                    $target->currency,
                    $target->start_date->toDateString(),
                );

                $inPeriodCurrency = $this->exchangeRateService->convert(
                    $amount,
                    $conversion['rate']
                );
                $exchangeRate = $conversion['rate'];
                $exchangeRateSource = $conversion['source_reference'];
            }

            $original = PayrollPeriod::forCompany($locked->company_id)->find($locked->original_period_id);

            PayrollLine::create([
                'company_id' => $locked->company_id,
                'payroll_employee_record_id' => $record->id,
                'source_type' => PayrollLineSourceType::RETROACTIVE_ADJUSTMENT,
                'source_id' => $locked->id,
                'payroll_component_id' => null,
                'description' => sprintf(
                    'Retroactive adjustment for %s: %s',
                    $original?->period_label ?? 'closed period',
                    $locked->explanation
                ),
                'direction' => $locked->direction,
                'amount' => $amount,
                'currency' => $locked->currency,
                'amount_in_period_currency' => $inPeriodCurrency,
                'exchange_rate' => $exchangeRate,
                'exchange_rate_source' => $exchangeRateSource,
                'calculation_metadata' => [
                    'retroactive_adjustment_id' => $locked->id,
                    'original_period_id' => $locked->original_period_id,
                    'source_type' => $locked->source_type,
                    'source_id' => $locked->source_id,
                    'explanation' => $locked->explanation,
                ],
            ]);

            if ($locked->direction === RetroactiveAdjustment::DIRECTION_DEDUCTION) {
                $record->deductions_total = Money::round(Money::add((string) $record->deductions_total, $inPeriodCurrency));
                $record->net_amount = Money::round(Money::sub((string) $record->net_amount, $inPeriodCurrency));
            } else {
                $record->other_additions_total = Money::round(Money::add((string) $record->other_additions_total, $inPeriodCurrency));
                $record->gross_amount = Money::round(Money::add((string) $record->gross_amount, $inPeriodCurrency));
                $record->net_amount = Money::round(Money::add((string) $record->net_amount, $inPeriodCurrency));
            }
            $record->save();

            $locked->forceFill([
                'status' => RetroactiveAdjustmentStatus::Applied,
                'applied_at' => now(),
            ])->save();

            return $locked->fresh();
        });
    }
}
