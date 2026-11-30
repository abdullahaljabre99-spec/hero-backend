<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Enums\RepaymentInstallmentStatus;
use App\Domain\FinancialRequest\Enums\RepaymentPlanStatus;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Overtime\Models\OvertimeRule;
use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollSetting;
use App\Domain\Payroll\Support\Money;
use Illuminate\Support\Collection;

/**
 * docs/CLAUDE.md "Payroll Determinism": "Payroll must be deterministic
 * and auditable... clear service/domain boundary." This is that
 * boundary — no calculation happens in a controller or action.
 *
 * Integration points (read-only against every other module — see
 * docs/DECISIONS.md ADR-23/24/28 for the specific rationale of each):
 * - Employee.current_salary / salary_currency (Phase 5) — base salary.
 * - attendance_daily_results.day_status = 'absent' (Phase 6) — absence deduction.
 * - leave_requests + leave_types.affects_payroll/is_paid (Phase 7) — unpaid-leave deduction.
 * - overtime_results.status = 'approved_for_payroll' (Phase 8) — overtime pay.
 * - payroll_components (this phase) — company-configured allowances/deductions/etc.
 *
 * Every amount is produced as a "line spec" (plain array), not persisted
 * here — CalculatePayrollPeriodAction owns the transactional
 * create/update of the actual payroll_lines rows, exactly the same
 * separation Overtime's CalculateOvertimeResultAction/
 * OvertimeCalculationService pair already established.
 */
class PayrollCalculationService
{
    public function __construct(
        private readonly ExchangeRateService $exchangeRateService,
    ) {}

    /**
     * @return array{lines: array<int, array<string, mixed>>, warnings: array<int, array{type: string, message: string}>}
     */
    public function buildForEmployee(PayrollPeriod $period, Employee $employee, PayrollSetting $settings, Collection $components): array
    {
        $lines = [];
        $warnings = [];
        $periodCurrency = $period->currency;
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $baseSalary = $employee->current_salary;
        $salaryCurrency = $employee->salary_currency ?? $periodCurrency;

        if ($baseSalary === null || (float) $baseSalary <= 0) {
            $warnings[] = [
                'type' => 'employee_without_salary',
                'message' => 'This employee has no base salary configured.',
            ];
            $baseSalaryInPeriodCurrency = '0';
        } else {
            $conversion = $this->exchangeRateService->resolve($period->company_id, $salaryCurrency, $periodCurrency, $start);
            $baseSalaryInPeriodCurrency = $this->exchangeRateService->convert((string) $baseSalary, $conversion['rate']);

            $lines[] = $this->line(
                PayrollLineSourceType::BASE_SALARY,
                null,
                null,
                'Base salary',
                'addition',
                (string) $baseSalary,
                $salaryCurrency,
                $baseSalaryInPeriodCurrency,
                $conversion,
            );
        }

        $dailyRate = Money::div($baseSalaryInPeriodCurrency, max(1, (int) $settings->standard_month_days));
        $hourlyRate = Money::div($dailyRate, max(0.01, (float) $settings->standard_hours_per_day));

        $profileAssignments = $settings->employee_profile_assignments ?? [];
        $profileId = is_array($profileAssignments)
            ? (string) ($profileAssignments[(string) $employee->id] ?? 'default')
            : 'default';
        $profiles = $settings->calculation_profiles ?? [];
        $employeeProfile = collect($profiles)->first(
            fn (array $profile) => (string) ($profile['id'] ?? '') === $profileId
        );
        if (! is_array($employeeProfile)) {
            $employeeProfile = collect($profiles)->first();
        }
        if (is_array($employeeProfile)) {
            $profileMonthDays = (int) ($employeeProfile['standard_month_days'] ?? $settings->standard_month_days);
            $profileHoursPerDay = max(0.01, (float) ($employeeProfile['standard_hours_per_day'] ?? $settings->standard_hours_per_day));
            $dailyRate = Money::div($baseSalaryInPeriodCurrency, max(1, $profileMonthDays));
            $hourlyRate = Money::div($dailyRate, $profileHoursPerDay);
        } else {
            $employeeProfile = [];
        }

        // Attendance: absence deduction (docs/WORKFLOWS.md §21 "absence deductions").
        $absentDays = AttendanceDailyResult::withoutGlobalScopes()
            ->where('company_id', $period->company_id)
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$start, $end])
            ->where('day_status', AttendanceDailyResult::STATUS_ABSENT)
            ->count();

        $hasAnyAttendance = AttendanceDailyResult::withoutGlobalScopes()
            ->where('company_id', $period->company_id)
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$start, $end])
            ->exists();

        if (! $hasAnyAttendance) {
            $warnings[] = [
                'type' => 'employee_without_attendance',
                'message' => 'No attendance records were found for this employee in this period.',
            ];
        }

        $absenceMethod = $employeeProfile['absence_deduction_method'] ?? $settings->absence_deduction_method;
        $absenceRate = $employeeProfile['absence_deduction_rate'] ?? $settings->absence_deduction_rate_multiplier;

        if ($absentDays > 0 && $absenceMethod !== 'none') {
            $absenceAmountPerDay = $absenceMethod === 'hourly'
                ? Money::mul(
                    $hourlyRate,
                    max(0.01, (float) ($employeeProfile['standard_hours_per_day'] ?? $settings->standard_hours_per_day))
                )
                : $dailyRate;
            $absenceAmountPerDay = Money::mul(
                $absenceAmountPerDay,
                (string) $absenceRate
            );
            $amount = Money::round(Money::mul($absenceAmountPerDay, $absentDays));
            $lines[] = $this->line(
                PayrollLineSourceType::ATTENDANCE_ABSENCE,
                null,
                null,
                sprintf('Absence deduction (%d day(s))', $absentDays),
                'deduction',
                $amount,
                $periodCurrency,
                $amount,
                null,
                [
                    'absent_days' => $absentDays,
                    'daily_rate' => $dailyRate,
                    'method' => $absenceMethod,
                    'rate_multiplier' => (string) $absenceRate,
                ],
            );
        }

        $lateMinutes = (int) AttendanceDailyResult::withoutGlobalScopes()
            ->where('company_id', $period->company_id)
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$start, $end])
            ->sum('late_minutes');

        $lateMethod = $employeeProfile['late_deduction_method'] ?? $settings->late_deduction_method;
        $lateRate = $employeeProfile['late_deduction_rate'] ?? $settings->late_deduction_rate_multiplier;

        if ($lateMinutes > 0 && $lateMethod !== 'none') {
            $lateBaseAmount = $lateMethod === 'daily'
                ? Money::mul(
                    $dailyRate,
                    Money::div((string) $lateMinutes, (string) (max(0.01, (float) ($employeeProfile['standard_hours_per_day'] ?? $settings->standard_hours_per_day)) * 60))
                )
                : Money::mul(
                    $hourlyRate,
                    Money::div((string) $lateMinutes, 60)
                );
            $amount = Money::round(Money::mul(
                $lateBaseAmount,
                (string) $lateRate
            ));

            $lines[] = $this->line(
                PayrollLineSourceType::ATTENDANCE_LATE,
                null,
                null,
                sprintf('Late attendance deduction (%d minute(s))', $lateMinutes),
                'deduction',
                $amount,
                $periodCurrency,
                $amount,
                null,
                [
                    'late_minutes' => $lateMinutes,
                    'hourly_rate' => $hourlyRate,
                    'daily_rate' => $dailyRate,
                    'method' => $lateMethod,
                    'rate_multiplier' => (string) $lateRate,
                ],
            );
        }

        $earlyExitMinutes = (int) AttendanceDailyResult::withoutGlobalScopes()
            ->where('company_id', $period->company_id)
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$start, $end])
            ->sum('early_exit_minutes');

        $earlyExitMethod = $employeeProfile['early_exit_deduction_method'] ?? 'none';
        $earlyExitRate = $employeeProfile['early_exit_deduction_rate'] ?? 1;

        if ($earlyExitMinutes > 0 && $earlyExitMethod !== 'none') {
            $earlyExitBaseAmount = $earlyExitMethod === 'daily'
                ? Money::mul(
                    $dailyRate,
                    Money::div((string) $earlyExitMinutes, (string) (max(0.01, (float) ($employeeProfile['standard_hours_per_day'] ?? $settings->standard_hours_per_day)) * 60))
                )
                : Money::mul(
                    $hourlyRate,
                    Money::div((string) $earlyExitMinutes, 60)
                );
            $amount = Money::round(Money::mul($earlyExitBaseAmount, (string) $earlyExitRate));

            $lines[] = $this->line(
                PayrollLineSourceType::ATTENDANCE_EARLY_EXIT,
                null,
                null,
                sprintf('Early exit deduction (%d minute(s))', $earlyExitMinutes),
                'deduction',
                $amount,
                $periodCurrency,
                $amount,
                null,
                [
                    'early_exit_minutes' => $earlyExitMinutes,
                    'hourly_rate' => $hourlyRate,
                    'daily_rate' => $dailyRate,
                    'method' => $earlyExitMethod,
                    'rate_multiplier' => (string) $earlyExitRate,
                ],
            );
        }

        // Leave: unpaid, payroll-affecting approved leave (docs/WORKFLOWS.md §21 "paid/unpaid leave").
        $unpaidLeaveRequests = LeaveRequest::withoutGlobalScopes()
            ->with('leaveType')
            ->where('company_id', $period->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where('start_date', '<=', $end)
            ->where('end_date', '>=', $start)
            ->get()
            ->filter(fn (LeaveRequest $lr) => $lr->leaveType !== null && $lr->leaveType->affects_payroll && ! $lr->leaveType->is_paid);

        foreach ($unpaidLeaveRequests as $leaveRequest) {
            $amount = Money::round(Money::mul($dailyRate, (string) $leaveRequest->number_of_days));
            $lines[] = $this->line(
                PayrollLineSourceType::LEAVE_DEDUCTION,
                $leaveRequest->id,
                null,
                sprintf('Unpaid leave deduction (%s, %s day(s))', $leaveRequest->leaveType->name, (string) $leaveRequest->number_of_days),
                'deduction',
                $amount,
                $periodCurrency,
                $amount,
                null,
                ['leave_request_id' => $leaveRequest->id, 'days' => (string) $leaveRequest->number_of_days, 'daily_rate' => $dailyRate],
            );
        }

        // Overtime: approved-for-payroll results (docs/DECISIONS.md ADR-21/ADR-26).
        $overtimeResults = OvertimeResult::forCompany($period->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', 'approved_for_payroll')
            ->whereBetween('date', [$start, $end])
            ->get();

        $hasUnapprovedOvertime = OvertimeAssignment::forCompany($period->company_id)
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$start, $end])
            ->whereIn('status', ['pending_hr', 'returned'])
            ->exists();

        if ($hasUnapprovedOvertime) {
            $warnings[] = [
                'type' => 'unapproved_overtime_pending',
                'message' => 'This employee has overtime assignments in this period that HR has not yet decided on.',
            ];
        }

        $overtimeRule = OvertimeRule::forCompany($period->company_id)->first();

        foreach ($overtimeResults as $result) {
            $hours = Money::div((string) $result->approved_minutes, 60);
            $calculationRateName = 'normal';
            $calculationRate = $overtimeRule?->normal_calculation_rate
                ?? $settings->overtime_rate_multiplier;

            if (in_array($result->day_type, ['holiday', 'weekend'], true)) {
                $calculationRateName = 'holiday';
                $calculationRate = $overtimeRule?->holiday_calculation_rate
                    ?? $settings->overtime_rate_multiplier;
                $calculationRate = $employeeProfile['holiday_deduction_rate']
                    ?? $calculationRate;
            } elseif ($result->shift?->is_night_shift) {
                $calculationRateName = 'night';
                $calculationRate = $overtimeRule?->night_calculation_rate
                    ?? $settings->overtime_rate_multiplier;
            }

            $amount = Money::round(Money::mul(Money::mul($hourlyRate, $hours), (string) $calculationRate));
            $lines[] = $this->line(
                PayrollLineSourceType::OVERTIME,
                $result->id,
                null,
                sprintf('Approved overtime (%s minutes)', (string) $result->approved_minutes),
                'addition',
                $amount,
                $periodCurrency,
                $amount,
                null,
                [
                    'overtime_result_id' => $result->id,
                    'approved_minutes' => $result->approved_minutes,
                    'hourly_rate' => $hourlyRate,
                    'calculation_rate_name' => $calculationRateName,
                    'multiplier' => (string) $calculationRate,
                ],
            );
        }

        // Company-configured payroll components (docs/DATABASE.md §24).
        foreach ($components as $component) {
            /** @var PayrollComponent $component */
            $assignedEmployeeIds = $component->employee_ids;
            if (is_array($assignedEmployeeIds) && count($assignedEmployeeIds) > 0
                && ! in_array((int) $employee->id, array_map('intval', $assignedEmployeeIds), true)) {
                continue;
            }

            if (! $component->isEffectiveForPeriod($start, $end)) {
                continue;
            }

            $componentCurrency = $component->currency ?? $periodCurrency;

            $rawAmount = $component->amount_type->value === 'percentage'
                ? Money::round(Money::mul($baseSalaryInPeriodCurrency, Money::div((string) $component->percentage_value, 100)))
                : Money::round((string) $component->fixed_amount);

            $conversion = $componentCurrency === $periodCurrency
                ? ['rate' => '1', 'source_reference' => 'same_currency']
                : $this->exchangeRateService->resolve($period->company_id, $componentCurrency, $periodCurrency, $start);

            $amountInPeriodCurrency = $componentCurrency === $periodCurrency
                ? $rawAmount
                : $this->exchangeRateService->convert($rawAmount, $conversion['rate']);

            $lines[] = $this->line(
                PayrollLineSourceType::PAYROLL_COMPONENT,
                null,
                $component->id,
                $component->name,
                $component->type->value,
                $rawAmount,
                $componentCurrency,
                $amountInPeriodCurrency,
                $conversion,
            );
        }

        // Phase 11 (ADR-34): due/overdue loan repayment installments become
        // deduction lines. Traceability: financial_requests -> liabilities
        // -> repayment_plans -> repayment_installments -> this payroll_line
        // (source_id). Nothing here mutates the installment/liability; that
        // only happens when the period is CLOSED (ClosePayrollPeriodAction).
        $dueInstallments = RepaymentInstallment::forCompany($period->company_id)
            ->whereHas('plan', fn ($q) => $q->where('employee_id', $employee->id)->where('status', RepaymentPlanStatus::Active->value))
            ->whereIn('status', [
                RepaymentInstallmentStatus::Pending->value,
                RepaymentInstallmentStatus::Overdue->value,
                RepaymentInstallmentStatus::PartiallyPaid->value,
            ])
            ->where('due_date', '<=', $end)
            ->orderBy('due_date')
            ->orderBy('sequence')
            ->get();

        // Spec §37: a loan (open financial-request liability) with no active
        // repayment plan raises a warning; whether it blocks approval is a
        // company setting. Warnings are regenerated on every calculation
        // (CalculatePayrollPeriodAction deletes then recreates them), so
        // repeated calculation cannot duplicate this one.
        $loanWithoutPlan = Liability::forCompany($period->company_id)
            ->where('employee_id', $employee->id)
            ->where('source_type', Liability::SOURCE_FINANCIAL_REQUEST)
            ->whereIn('status', [LiabilityStatus::Active->value, LiabilityStatus::PartiallyPaid->value, LiabilityStatus::Overdue->value])
            ->where('remaining_amount', '>', 0)
            ->whereDoesntHave('repaymentPlan', fn ($q) => $q->where('status', RepaymentPlanStatus::Active->value))
            ->count();

        if ($loanWithoutPlan > 0) {
            $warnings[] = [
                'type' => 'loan_without_repayment_plan',
                'message' => sprintf('This employee has %d open loan(s) without an active repayment plan.', $loanWithoutPlan),
            ];
        }

        foreach ($dueInstallments as $installment) {
            $outstanding = Money::sub((string) $installment->expected_amount, (string) $installment->paid_amount);
            if (Money::compare($outstanding, 0) <= 0) {
                continue;
            }

            $conversion = $installment->currency === $periodCurrency
                ? ['rate' => '1', 'source_reference' => 'same_currency']
                : $this->exchangeRateService->resolve($period->company_id, $installment->currency, $periodCurrency, $start);

            $amountInPeriodCurrency = $installment->currency === $periodCurrency
                ? Money::round($outstanding)
                : $this->exchangeRateService->convert(Money::round($outstanding), $conversion['rate']);

            $lines[] = $this->line(
                PayrollLineSourceType::LOAN_REPAYMENT,
                $installment->id,
                null,
                sprintf('Loan repayment installment #%d', $installment->sequence),
                'deduction',
                Money::round($outstanding),
                $installment->currency,
                $amountInPeriodCurrency,
                $conversion,
                [
                    'repayment_installment_id' => $installment->id,
                    'repayment_plan_id' => $installment->repayment_plan_id,
                    'installment_sequence' => $installment->sequence,
                    'installment_due_date' => $installment->due_date->toDateString(),
                ],
            );
        }

        return ['lines' => $lines, 'warnings' => $warnings];
    }

    private function line(
        string $sourceType,
        ?int $sourceId,
        ?int $componentId,
        string $description,
        string $direction,
        string $amount,
        string $currency,
        string $amountInPeriodCurrency,
        ?array $conversion,
        ?array $metadata = null,
    ): array {
        return [
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'payroll_component_id' => $componentId,
            'description' => $description,
            'direction' => $direction,
            'amount' => $amount,
            'currency' => $currency,
            'amount_in_period_currency' => $amountInPeriodCurrency,
            'exchange_rate' => $conversion['rate'] ?? null,
            'exchange_rate_source' => $conversion['source_reference'] ?? null,
            'calculation_metadata' => $metadata,
        ];
    }
}
