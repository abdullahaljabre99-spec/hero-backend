<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Exceptions\PayrollLockedException;
use App\Domain\Payroll\Exceptions\PayrollTransitionException;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollSetting;
use App\Domain\Payroll\Models\PayrollWarning;
use App\Domain\Payroll\Services\PayrollCalculationService;
use App\Domain\Payroll\Services\PayrollLockService;
use App\Domain\Payroll\Services\PayrollSettingService;
use App\Domain\Payroll\Services\PayrollWarningService;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §21 "Opening / preparing period" + "Review". Bulk,
 * idempotent, re-runnable while the period is open/in_review (mirrors
 * Overtime's CalculateOvertimeResultAction "recalculation overwrites"
 * idempotency pattern) — never once the period is approved/closed
 * (PayrollLockService).
 *
 * Recalculation preserves existing manual-adjustment lines (never
 * deletes/regenerates them — those are a separate, independently
 * authorized action, docs/DATABASE.md §28) and folds their total into
 * deductions/additions.
 */
class CalculatePayrollPeriodAction
{
    public function __construct(
        private readonly PayrollLockService $lockService,
        private readonly PayrollSettingService $settingService,
        private readonly PayrollCalculationService $calculationService,
        private readonly PayrollWarningService $warningService,
    ) {}

    /**
     * @throws PayrollValidationException
     * @throws PayrollLockedException
     */
    public function execute(PayrollPeriod $period): PayrollPeriod
    {
        return DB::transaction(function () use ($period) {
            // Serialize recalculation with period closure. The lock check must
            // use the row locked in this transaction, not a stale controller
            // model checked before the transaction began.
            $period = PayrollPeriod::forCompany($period->company_id)
                ->lockForUpdate()
                ->findOrFail($period->id);

            $this->lockService->assertNotLocked($period);

            if ($period->status->value === 'approved') {
                throw new PayrollTransitionException('approved', 'recalculated', 'payroll period');
            }

            $employees = Employee::withoutGlobalScopes()
                ->where('company_id', $period->company_id)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhereNotIn('status', ['terminated', 'resigned', 'suspended', 'inactive']);
                })
                ->get();

            if ($employees->isEmpty()) {
                throw PayrollValidationException::noEligibleEmployees();
            }

            $settings = $this->settingService->forCompany($period->company_id);
            $components = PayrollComponent::forCompany($period->company_id)->active()->get();

            foreach ($employees as $employee) {
                $this->calculateForEmployee($period, $employee, $settings, $components);
            }

            return $period->fresh();
        });
    }

    private function calculateForEmployee(PayrollPeriod $period, Employee $employee, PayrollSetting $settings, Collection $components): void
    {
        /** @var PayrollEmployeeRecord $record */
        $record = PayrollEmployeeRecord::forCompany($period->company_id)
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->lockForUpdate()
            ->first();

        if ($record === null) {
            $record = PayrollEmployeeRecord::create([
                'company_id' => $period->company_id,
                'payroll_period_id' => $period->id,
                'employee_id' => $employee->id,
                'currency' => $period->currency,
                'status' => 'pending',
                'calculation_version' => 0,
            ]);
        }

        $built = $this->calculationService->buildForEmployee($period, $employee, $settings, $components);

        // Recalculation regenerates every automatic line but preserves
        // manual adjustments (a separate, independently authorized
        // action — docs/DATABASE.md §28) and already-applied retroactive
        // adjustments (Phase 10, ADR-29: an applied arrears line is a
        // fixed, traceable input of this period, never regenerated).
        PayrollLine::forCompany($period->company_id)
            ->where('payroll_employee_record_id', $record->id)
            ->whereNotIn('source_type', [
                PayrollLineSourceType::MANUAL_ADJUSTMENT,
                PayrollLineSourceType::RETROACTIVE_ADJUSTMENT,
            ])
            ->delete();

        foreach ($built['lines'] as $lineData) {
            PayrollLine::create(array_merge($lineData, [
                'company_id' => $period->company_id,
                'payroll_employee_record_id' => $record->id,
            ]));
        }

        $allLines = PayrollLine::forCompany($period->company_id)
            ->where('payroll_employee_record_id', $record->id)
            ->get();

        $totals = $this->aggregate($allLines, $components);

        $record->forceFill(array_merge($totals, [
            'calculation_version' => $record->calculation_version + 1,
            'status' => 'calculated',
            'calculated_at' => now(),
        ]))->save();

        $previousNet = $this->warningService->previousNetAmount($record->fresh(['period']));
        $resolvedWarnings = $this->warningService->resolve($built['warnings'], $settings, $totals['net_amount'], $previousNet);

        PayrollWarning::forCompany($period->company_id)
            ->where('payroll_employee_record_id', $record->id)
            ->delete();

        foreach ($resolvedWarnings as $warning) {
            PayrollWarning::create([
                'company_id' => $period->company_id,
                'payroll_employee_record_id' => $record->id,
                'type' => $warning['type'],
                'message' => $warning['message'],
                'blocks_approval' => $warning['blocks_approval'],
                'resolved' => false,
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function aggregate($lines, Collection $components): array
    {
        $componentCategoryById = $components->keyBy('id')->map(fn (PayrollComponent $c) => $c->category);
        $componentGrossById = $components->keyBy('id')->map(fn (PayrollComponent $c) => (bool) $c->affects_gross);
        $componentNetById = $components->keyBy('id')->map(fn (PayrollComponent $c) => (bool) $c->affects_net);

        $allowances = $incentives = $commissions = $otherAdditions = $overtime = $deductions = $loans = '0';
        $baseSalary = '0';
        $net = '0';

        foreach ($lines as $line) {
            $amount = (string) $line->amount_in_period_currency;

            if ($line->source_type === PayrollLineSourceType::BASE_SALARY) {
                $baseSalary = $amount;
                $net = Money::add($net, $amount);

                continue;
            }

            if ($line->source_type === PayrollLineSourceType::OVERTIME) {
                $overtime = Money::add($overtime, $amount);
                $net = Money::add($net, $amount);

                continue;
            }

            if ($line->source_type === PayrollLineSourceType::PAYROLL_COMPONENT) {
                $component = $components->firstWhere('id', $line->payroll_component_id);
                $affectsGross = $componentGrossById->get($line->payroll_component_id, true);
                $affectsNet = $componentNetById->get($line->payroll_component_id, true);

                if ($line->direction === 'deduction') {
                    $deductions = Money::add($deductions, $amount);
                    if ($affectsNet) {
                        $net = Money::sub($net, $amount);
                    }

                    continue;
                }

                if ($affectsGross) {
                    $category = $componentCategoryById->get($line->payroll_component_id, 'other');
                    match ($category) {
                        'allowance' => $allowances = Money::add($allowances, $amount),
                        'incentive' => $incentives = Money::add($incentives, $amount),
                        'commission' => $commissions = Money::add($commissions, $amount),
                        default => $otherAdditions = Money::add($otherAdditions, $amount),
                    };
                }
                if ($affectsNet) {
                    $net = Money::add($net, $amount);
                }

                continue;
            }

            if ($line->source_type === PayrollLineSourceType::LOAN_REPAYMENT) {
                $deductions = Money::add($deductions, $amount);
                $loans = Money::add($loans, $amount);
                $net = Money::sub($net, $amount);

                continue;
            }

            if ($line->direction === 'deduction') {
                $deductions = Money::add($deductions, $amount);
                $net = Money::sub($net, $amount);

                continue;
            }

            if (in_array($line->source_type, [PayrollLineSourceType::MANUAL_ADJUSTMENT, PayrollLineSourceType::RETROACTIVE_ADJUSTMENT], true)) {
                $otherAdditions = Money::add($otherAdditions, $amount);
                $net = Money::add($net, $amount);

                continue;
            }

            $otherAdditions = Money::add($otherAdditions, $amount);
            $net = Money::add($net, $amount);
        }

        $gross = Money::sum([$baseSalary, $allowances, $incentives, $commissions, $otherAdditions, $overtime]);

        return [
            'base_salary_amount' => Money::round($baseSalary),
            'allowances_total' => Money::round($allowances),
            'overtime_total' => Money::round($overtime),
            'incentives_total' => Money::round($incentives),
            'commissions_total' => Money::round($commissions),
            'other_additions_total' => Money::round($otherAdditions),
            'deductions_total' => Money::round($deductions),
            'advances_total' => '0.00',
            'loans_total' => Money::round($loans),
            'gross_amount' => Money::round($gross),
            'net_amount' => Money::round($net),
        ];
    }
}
