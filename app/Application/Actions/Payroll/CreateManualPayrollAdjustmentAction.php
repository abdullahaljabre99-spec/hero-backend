<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollManualAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\PayrollLockService;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * docs/DATABASE.md §28 "payroll_manual_adjustments": old value, new
 * value, reason, user, date. Creates both the audit record AND a
 * corresponding payroll_line (so it is reflected in totals/payslip),
 * then re-aggregates the parent record's totals. Blocked once the
 * period is closed (PayrollLockService) — a closed period cannot be
 * manually adjusted directly; docs/WORKFLOWS.md §28's retroactive
 * correction path is Phase 10.
 */
class CreateManualPayrollAdjustmentAction
{
    public function __construct(
        private readonly PayrollLockService $lockService,
    ) {}

    public function execute(PayrollEmployeeRecord $record, string $newValue, string $direction, string $reason, int $createdByUserId): PayrollManualAdjustment
    {
        return DB::transaction(function () use ($record, $newValue, $direction, $reason, $createdByUserId) {
            // Lock the parent period first so a manual edit cannot pass a
            // stale lock check while another request closes the payroll.
            $period = PayrollPeriod::forCompany($record->company_id)
                ->lockForUpdate()
                ->findOrFail($record->payroll_period_id);
            $this->lockService->assertNotLocked($period);

            $record = PayrollEmployeeRecord::forCompany($period->company_id)
                ->where('payroll_period_id', $period->id)
                ->lockForUpdate()
                ->findOrFail($record->id);

            $previousValue = (string) ($direction === 'deduction' ? $record->deductions_total : $record->other_additions_total);
            $delta = Money::round(Money::sub($newValue, $previousValue));

            $adjustment = PayrollManualAdjustment::create([
                'company_id' => $record->company_id,
                'payroll_period_id' => $record->payroll_period_id,
                'payroll_employee_record_id' => $record->id,
                'previous_value' => $previousValue,
                'new_value' => Money::round($newValue),
                'delta' => $delta,
                'direction' => $direction,
                'reason' => $reason,
                'created_by_user_id' => $createdByUserId,
                'created_at' => now(),
            ]);

            PayrollLine::create([
                'company_id' => $record->company_id,
                'payroll_employee_record_id' => $record->id,
                'source_type' => PayrollLineSourceType::MANUAL_ADJUSTMENT,
                'source_id' => $adjustment->id,
                'payroll_component_id' => null,
                'description' => 'Manual adjustment: '.$reason,
                'direction' => $direction,
                'amount' => Money::round($newValue),
                'currency' => $record->currency,
                'amount_in_period_currency' => Money::round($newValue),
                'exchange_rate' => null,
                'exchange_rate_source' => null,
                'calculation_metadata' => ['manual_adjustment_id' => $adjustment->id],
            ]);

            $field = $direction === 'deduction' ? 'deductions_total' : 'other_additions_total';
            $newFieldTotal = Money::round(Money::add((string) $record->{$field}, $newValue));
            $record->{$field} = $newFieldTotal;

            $record->gross_amount = $direction === 'deduction'
                ? $record->gross_amount
                : Money::round(Money::add((string) $record->gross_amount, $newValue));

            $record->net_amount = $direction === 'deduction'
                ? Money::round(Money::sub((string) $record->net_amount, $newValue))
                : Money::round(Money::add((string) $record->net_amount, $newValue));

            $record->save();

            return $adjustment;
        });
    }
}
