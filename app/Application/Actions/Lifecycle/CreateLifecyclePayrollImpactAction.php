<?php

namespace App\Application\Actions\Lifecycle;

use App\Application\Actions\Payroll\CreateRetroactiveAdjustmentAction;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\LifecyclePayrollImpact;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\ExchangeRateService;
use App\Domain\Payroll\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Payroll impact of an executed, salary-affecting lifecycle operation
 * (ADR-36). A closed payroll is an absolute lock (ADR-28/29): it is NEVER
 * touched. For every CLOSED period that overlaps the effective date and
 * already contains the employee, the salary difference for the affected
 * share of the period becomes a Retroactive Adjustment (arrears), pending
 * until the next open period picks it up. Open periods need nothing: they
 * are (re)calculated from employees.current_salary. A period that is in
 * review/approved cannot be fixed by either path, so the execution is
 * refused instead of silently losing the impact.
 */
class CreateLifecyclePayrollImpactAction
{
    public function __construct(
        private readonly CreateRetroactiveAdjustmentAction $createRetroactiveAdjustment,
        private readonly ExchangeRateService $exchangeRates,
    ) {}

    /**
     * @return array<int, LifecyclePayrollImpact>
     *
     * @throws LifecycleException
     */
    public function execute(
        Employee $employee,
        string $sourceType,
        int $sourceId,
        string $oldSalary,
        string $newSalary,
        ?string $salaryCurrency,
        string $effectiveDate,
        int $actorUserId,
    ): array {
        $effective = CarbonImmutable::parse($effectiveDate)->startOfDay();
        $impacts = [];

        $periods = PayrollPeriod::forCompany($employee->company_id)
            ->whereDate('end_date', '>=', $effective->toDateString())
            ->orderBy('start_date')
            ->get();

        foreach ($periods as $period) {
            $hasRecord = PayrollEmployeeRecord::forCompany($employee->company_id)
                ->where('payroll_period_id', $period->id)
                ->where('employee_id', $employee->id)
                ->exists();

            if (! $hasRecord) {
                continue;
            }

            if ($period->status === PayrollPeriodStatus::Closed) {
                $impact = $this->closedPeriodImpact(
                    $employee, $period, $sourceType, $sourceId, $oldSalary, $newSalary, $salaryCurrency, $effective, $actorUserId
                );

                if ($impact !== null) {
                    $impacts[] = $impact;
                }

                continue;
            }

            if ($period->status !== PayrollPeriodStatus::Open) {
                throw LifecycleException::payrollPeriodInProgress($period->period_label);
            }
        }

        return $impacts;
    }

    private function closedPeriodImpact(
        Employee $employee,
        PayrollPeriod $period,
        string $sourceType,
        int $sourceId,
        string $oldSalary,
        string $newSalary,
        ?string $salaryCurrency,
        CarbonImmutable $effective,
        int $actorUserId,
    ): ?LifecyclePayrollImpact {
        $start = CarbonImmutable::parse($period->start_date)->startOfDay();
        $end = CarbonImmutable::parse($period->end_date)->startOfDay();

        $totalDays = $start->diffInDays($end) + 1;
        $affectedFrom = $effective->greaterThan($start) ? $effective : $start;
        $affectedDays = $affectedFrom->diffInDays($end) + 1;
        $fraction = Money::div((string) $affectedDays, (string) $totalDays);

        $currency = $salaryCurrency ?? $period->currency;

        try {
            $oldInPeriod = $this->toPeriodCurrency($employee->company_id, $oldSalary, $currency, $period);
            $newInPeriod = $this->toPeriodCurrency($employee->company_id, $newSalary, $currency, $period);
        } catch (PayrollValidationException $e) {
            throw LifecycleException::payrollImpactFailed($e->getMessage());
        }

        $difference = Money::mul(Money::sub($newInPeriod, $oldInPeriod), $fraction);
        $amount = Money::round($difference);

        if (Money::compare($amount, '0') === 0) {
            return null;
        }

        $direction = Money::compare($amount, '0') > 0 ? 'addition' : 'deduction';
        $absolute = ltrim($amount, '-');

        return DB::transaction(function () use (
            $employee, $period, $sourceType, $sourceId, $oldSalary, $newSalary, $currency, $fraction, $absolute, $direction, $actorUserId, $effective
        ) {
            $impact = LifecyclePayrollImpact::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'payroll_period_id' => $period->id,
                'salary_currency' => $currency,
                'old_salary' => $oldSalary,
                'new_salary' => $newSalary,
                'period_currency' => $period->currency,
                'fraction' => $fraction,
                'amount' => $absolute,
                'direction' => $direction,
            ]);

            try {
                $adjustment = $this->createRetroactiveAdjustment->execute(
                    $employee,
                    $period,
                    $absolute,
                    $direction,
                    $period->currency,
                    sprintf('Lifecycle %s effective %s affecting closed period "%s"', $sourceType, $effective->toDateString(), $period->period_label),
                    LifecyclePayrollImpact::RETROACTIVE_SOURCE_TYPE,
                    $impact->id,
                    $actorUserId,
                );
            } catch (Throwable $e) {
                throw LifecycleException::payrollImpactFailed($e->getMessage());
            }

            $impact->update(['retroactive_adjustment_id' => $adjustment->id]);

            return $impact->fresh();
        });
    }

    private function toPeriodCurrency(int $companyId, string $amount, string $from, PayrollPeriod $period): string
    {
        if ($from === $period->currency) {
            return Money::round($amount);
        }

        $resolved = $this->exchangeRates->resolve($companyId, $from, $period->currency, CarbonImmutable::parse($period->start_date)->toDateString());

        return $this->exchangeRates->convert($amount, $resolved['rate']);
    }
}
