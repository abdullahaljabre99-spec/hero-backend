<?php

namespace App\Domain\Termination\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Payroll\Enums\PayrollLineSourceType;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Services\ExchangeRateService;
use App\Domain\Payroll\Services\PayrollCalculationService;
use App\Domain\Payroll\Services\PayrollSettingService;
use App\Domain\Payroll\Support\Money;
use App\Domain\Termination\Enums\ClearanceItemStatus;
use App\Domain\Termination\Enums\SettlementCategory as Cat;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationLeaveRule;
use App\Domain\Termination\Models\TerminationLiabilityCategory;
use Carbon\CarbonImmutable;

/**
 * Deterministic, side-effect free final settlement calculation (ADR-40/41).
 * It READS Payroll / Leave / Overtime / Attendance / Loans results and builds
 * line specs; the persisting action owns the transaction. Nothing here
 * re-implements payroll logic: absence, unpaid leave, approved overtime and
 * payroll components come from PayrollCalculationService evaluated on an
 * UNSAVED period spanning the settlement window; the only arithmetic added
 * here is day apportionment with Payroll's own configured `standard_month_days`.
 * Same inputs + same stored records => same output.
 */
class FinalSettlementCalculator
{
    public function __construct(
        private readonly PayrollSettingService $payrollSettings,
        private readonly PayrollCalculationService $payrollCalculation,
        private readonly ExchangeRateService $exchangeRates,
    ) {}

    /**
     * @param  array<int, array{category: string, description: string, amount: string, currency?: string|null}>  $manualLines
     * @return array{
     *   currency: string, from: ?CarbonImmutable, to: CarbonImmutable, days: int, standard_month_days: int,
     *   daily_rate: string, lines: array<int, array<string, mixed>>, impacts: array<int, array<string, mixed>>,
     *   warnings: array<int, array{type: string, message: string}>
     * }
     *
     * @throws TerminationException
     */
    public function calculate(TerminationCase $case, Employee $employee, ?string $salaryFromOverride, array $manualLines): array
    {
        $companyId = $case->company_id;
        $currency = $employee->salary_currency;

        if ($currency === null || $currency === '') {
            throw TerminationException::currencyUnresolved();
        }

        $to = CarbonImmutable::parse($case->effective_date)->startOfDay();
        $settings = $this->payrollSettings->forCompany($companyId);
        $divisor = max(1, (int) $settings->standard_month_days);
        $warnings = [];

        [$from, $days] = $this->resolveWindow($case, $employee, $to, $salaryFromOverride);

        if ($days > $divisor) {
            $warnings[] = [
                'type' => 'salary_window_exceeds_standard_month',
                'message' => sprintf('The unpaid salary window is %d day(s), longer than the payroll standard month (%d days). Verify salary_from_date.', $days, $divisor),
            ];
        }

        $salary = $employee->current_salary === null ? '0' : (string) $employee->current_salary;
        if (Money::compare($salary, 0) <= 0) {
            $warnings[] = ['type' => 'employee_without_salary', 'message' => 'This employee has no base salary configured.'];
        }
        $dailyRate = Money::div($salary, $divisor);

        $lines = [];

        try {
            if ($days > 0) {
                array_push($lines, ...$this->windowLines($case, $employee, $currency, $from, $to, $days, $divisor, $dailyRate, $settings, $warnings));
            }

            array_push($lines, ...$this->leaveLines($case, $employee, $to, $dailyRate, $currency));
            array_push($lines, ...$this->liabilityLines($case, $to, $currency));
            array_push($lines, ...$this->clearanceLines($case, $to, $currency));

            $impacts = $this->payrollImpacts($case, $employee, $to, $currency);
            foreach ($impacts as $impact) {
                $lines[] = $this->line(Cat::DIRECTION_DEDUCTION, Cat::PAYROLL_OVERPAYMENT, sprintf('Salary already paid in closed payroll period "%s" after the termination date', $impact['period_label']), $impact['amount_settlement'], [
                    'quantity' => (string) $impact['affected_days'],
                    'source_type' => 'termination_payroll_impact',
                    'impact_period_id' => $impact['payroll_period_id'],
                    'source_amount' => $impact['amount'],
                    'source_currency' => $impact['currency'],
                    'exchange_rate' => $impact['exchange_rate'],
                    'exchange_rate_source' => $impact['exchange_rate_source'],
                    'basis' => $impact['explanation'],
                ], $currency);
            }

            foreach ($manualLines as $manual) {
                $lines[] = $this->manualLine($companyId, $manual, $currency, $to);
            }
        } catch (PayrollValidationException $e) {
            throw new TerminationException($e->getMessage(), 'settlement_calculation_failed', 422);
        }

        return [
            'currency' => $currency,
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'standard_month_days' => $divisor,
            'daily_rate' => $dailyRate,
            'lines' => $lines,
            'impacts' => $impacts,
            'warnings' => $warnings,
        ];
    }

    /**
     * Sum helper used by the persisting action.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{total_dues: string, total_deductions: string, net_amount: string, payable_amount: string, shortfall_amount: string}
     */
    public function totals(array $lines): array
    {
        $dues = Money::sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['direction'] === Cat::DIRECTION_DUE)));
        $deductions = Money::sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['direction'] === Cat::DIRECTION_DEDUCTION)));
        $net = Money::round(Money::sub($dues, $deductions));

        return [
            'total_dues' => $dues,
            'total_deductions' => $deductions,
            'net_amount' => $net,
            'payable_amount' => Money::compare($net, 0) > 0 ? $net : '0.00',
            'shortfall_amount' => Money::compare($net, 0) < 0 ? Money::round(ltrim($net, '-')) : '0.00',
        ];
    }

    /**
     * Salary is owed from the day after the latest CLOSED payroll period that contains the employee
     * (closed payroll is never touched), or from the hire/work start when there is none, unless HR
     * states the start explicitly.
     *
     * @return array{0: ?CarbonImmutable, 1: int}
     */
    private function resolveWindow(TerminationCase $case, Employee $employee, CarbonImmutable $to, ?string $override): array
    {
        $lastClosedEnd = PayrollPeriod::withoutGlobalScopes()
            ->where('company_id', $case->company_id)
            ->where('status', 'closed')
            ->whereIn('id', PayrollEmployeeRecord::withoutGlobalScopes()
                ->where('company_id', $case->company_id)->where('employee_id', $employee->id)->select('payroll_period_id'))
            ->max('end_date');

        $lastClosed = $lastClosedEnd === null ? null : CarbonImmutable::parse($lastClosedEnd)->startOfDay();

        if ($override !== null) {
            $from = CarbonImmutable::parse($override)->startOfDay();

            if ($lastClosed !== null && $from->lessThanOrEqualTo($lastClosed)) {
                throw TerminationException::salaryWindowInvalid(sprintf('salary_from_date overlaps closed payroll (closed through %s); closed payroll is never recalculated.', $lastClosed->toDateString()));
            }
            if ($from->greaterThan($to)) {
                throw TerminationException::salaryWindowInvalid('salary_from_date cannot be after the termination effective date.');
            }
        } elseif ($lastClosed !== null) {
            $from = $lastClosed->addDay();
        } else {
            $start = $employee->work_start_date ?? $employee->hire_date;
            if ($start === null) {
                throw TerminationException::salaryWindowInvalid('The employee has no closed payroll and no hire/work start date; provide salary_from_date.');
            }
            $from = CarbonImmutable::parse($start)->startOfDay();
        }

        if ($from->greaterThan($to)) {
            return [$from, 0]; // already paid through (or beyond) the termination date
        }

        return [$from, (int) $from->diffInDays($to) + 1];
    }

    /**
     * @param  array<int, array{type: string, message: string}>  $warnings
     * @return array<int, array<string, mixed>>
     */
    private function windowLines(TerminationCase $case, Employee $employee, string $currency, CarbonImmutable $from, CarbonImmutable $to, int $days, int $divisor, string $dailyRate, $payrollSettings, array &$warnings): array
    {
        $lines = [];
        $salaryAmount = Money::round(Money::mul($dailyRate, $days));

        if (Money::compare($salaryAmount, 0) > 0) {
            $lines[] = $this->line(Cat::DIRECTION_DUE, Cat::SALARY, sprintf('Salary %s to %s', $from->toDateString(), $to->toDateString()), $salaryAmount, [
                'quantity' => (string) $days,
                'source_type' => 'employee',
                'source_id' => $employee->id,
                'basis' => sprintf('%s monthly salary / %d standard month days = %s per day x %d day(s)', $employee->current_salary, $divisor, $dailyRate, $days),
            ], $currency);
        }

        $period = (new PayrollPeriod)->forceFill([
            'company_id' => $case->company_id,
            'start_date' => $from->toDateString(),
            'end_date' => $to->toDateString(),
            'currency' => $currency,
        ]);

        $components = PayrollComponent::forCompany($case->company_id)->active()->get();
        $built = $this->payrollCalculation->buildForEmployee($period, $employee, $payrollSettings, $components);

        foreach ($built['warnings'] as $warning) {
            $warnings[] = $warning;
        }

        foreach ($built['lines'] as $spec) {
            $amount = (string) $spec['amount_in_period_currency'];

            switch ($spec['source_type']) {
                case PayrollLineSourceType::PAYROLL_COMPONENT:
                    $prorated = Money::round(Money::mul(Money::div($amount, $divisor), $days));
                    $component = $components->firstWhere('id', $spec['payroll_component_id']);
                    $category = $spec['direction'] === 'deduction'
                        ? Cat::OTHER_DEDUCTION
                        : (in_array($component?->category, ['allowance', 'incentive', 'commission'], true) ? $component->category : Cat::OTHER_DUE);
                    if (Money::compare($prorated, 0) > 0) {
                        $lines[] = $this->line($spec['direction'] === 'deduction' ? Cat::DIRECTION_DEDUCTION : Cat::DIRECTION_DUE, $category, $spec['description'], $prorated, [
                            'quantity' => (string) $days,
                            'source_type' => 'payroll_component',
                            'source_id' => $spec['payroll_component_id'],
                            'basis' => sprintf('Monthly component amount %s apportioned over %d of %d standard month days', $amount, $days, $divisor),
                        ], $currency);
                    }
                    break;
                case PayrollLineSourceType::ATTENDANCE_ABSENCE:
                    $lines[] = $this->line(Cat::DIRECTION_DEDUCTION, Cat::ABSENCE, $spec['description'], Money::round($amount), [
                        'source_type' => 'attendance_absence',
                        'basis' => 'Absent days in the settlement window valued at the payroll daily rate',
                    ], $currency);
                    break;
                case PayrollLineSourceType::LEAVE_DEDUCTION:
                    $lines[] = $this->line(Cat::DIRECTION_DEDUCTION, Cat::OTHER_DEDUCTION, $spec['description'], Money::round($amount), [
                        'source_type' => 'leave_request',
                        'source_id' => $spec['source_id'],
                        'basis' => 'Approved unpaid leave in the settlement window',
                    ], $currency);
                    break;
                case PayrollLineSourceType::OVERTIME:
                    $lines[] = $this->line(Cat::DIRECTION_DUE, Cat::OVERTIME, $spec['description'], Money::round($amount), [
                        'source_type' => 'overtime_result',
                        'source_id' => $spec['source_id'],
                        'basis' => 'Overtime approved for payroll (never raw attendance time)',
                    ], $currency);
                    break;
                default:
                    // base_salary is replaced by the apportioned salary line above; loan_repayment
                    // installments are replaced by the liability netting lines.
                    break;
            }
        }

        return $lines;
    }

    /**
     * Accrued leave of the company-designated payable leave types, valued at the daily rate.
     *
     * @return array<int, array<string, mixed>>
     */
    private function leaveLines(TerminationCase $case, Employee $employee, CarbonImmutable $to, string $dailyRate, string $currency): array
    {
        $lines = [];
        $leaveTypeIds = TerminationLeaveRule::withoutGlobalScopes()->where('company_id', $case->company_id)->pluck('leave_type_id');

        foreach ($leaveTypeIds as $leaveTypeId) {
            $account = LeaveBalanceAccount::withoutGlobalScopes()
                ->where('company_id', $case->company_id)
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveTypeId)
                ->where('period_year', $to->year)
                ->first();

            if ($account === null) {
                continue;
            }

            $available = $account->recomputeAvailable();
            if ($available <= 0) {
                continue;
            }

            $amount = Money::round(Money::mul($dailyRate, (string) $available));
            if (Money::compare($amount, 0) <= 0) {
                continue;
            }

            $lines[] = $this->line(Cat::DIRECTION_DUE, Cat::ACCRUED_LEAVE, sprintf('Accrued leave balance (%s day(s), %d)', $available, $to->year), $amount, [
                'quantity' => (string) $available,
                'source_type' => 'leave_balance_account',
                'source_id' => $account->id,
                'basis' => sprintf('Available leave balance %s day(s) x daily rate %s', $available, $dailyRate),
            ], $currency);
        }

        return $lines;
    }

    /**
     * Every outstanding liability (advances, loans, others) read from the Phase 11 register.
     *
     * @return array<int, array<string, mixed>>
     */
    private function liabilityLines(TerminationCase $case, CarbonImmutable $to, string $currency): array
    {
        $categories = TerminationLiabilityCategory::withoutGlobalScopes()->where('company_id', $case->company_id)
            ->pluck('category', 'financial_request_type_id');

        $liabilities = Liability::withoutGlobalScopes()
            ->where('company_id', $case->company_id)
            ->where('employee_id', $case->employee_id)
            ->whereIn('status', [LiabilityStatus::Active->value, LiabilityStatus::PartiallyPaid->value, LiabilityStatus::Overdue->value])
            ->where('remaining_amount', '>', 0)
            ->orderBy('id')
            ->get();

        $lines = [];
        foreach ($liabilities as $liability) {
            $typeId = null;
            $typeName = 'Financial';
            if ($liability->source_type === Liability::SOURCE_FINANCIAL_REQUEST) {
                $request = FinancialRequest::withoutGlobalScopes()->where('company_id', $case->company_id)->find($liability->source_id);
                $typeId = $request?->financial_request_type_id;
                $typeName = $typeId === null ? $typeName : (FinancialRequestType::withoutGlobalScopes()->whereKey($typeId)->value('name') ?? $typeName);
            }

            $category = $typeId !== null ? ($categories[$typeId] ?? Cat::LIABILITY) : Cat::LIABILITY;
            $remaining = (string) $liability->remaining_amount;
            $fx = $this->exchangeRates->resolve($case->company_id, $liability->currency, $currency, $to->toDateString());

            $lines[] = $this->line(Cat::DIRECTION_DEDUCTION, $category, sprintf('%s obligation outstanding balance', $typeName), $this->exchangeRates->convert($remaining, $fx['rate']), [
                'source_type' => 'liability',
                'source_id' => $liability->id,
                'source_amount' => $remaining,
                'source_currency' => $liability->currency,
                'exchange_rate' => $fx['rate'],
                'exchange_rate_source' => $fx['source_reference'],
                'basis' => sprintf('Remaining %s of original %s on liability #%d', $remaining, $liability->original_amount, $liability->id),
            ], $currency);
        }

        return $lines;
    }

    /**
     * Clearance items settled by deduction (unreturned assets, money owed, ...).
     *
     * @return array<int, array<string, mixed>>
     */
    private function clearanceLines(TerminationCase $case, CarbonImmutable $to, string $currency): array
    {
        $items = ClearanceItem::withoutGlobalScopes()
            ->where('company_id', $case->company_id)
            ->where('termination_case_id', $case->id)
            ->where('status', ClearanceItemStatus::Deducted->value)
            ->orderBy('id')->get();

        $lines = [];
        foreach ($items as $item) {
            $sourceCurrency = $item->deduction_currency ?? $currency;
            $fx = $this->exchangeRates->resolve($case->company_id, $sourceCurrency, $currency, $to->toDateString());

            $lines[] = $this->line(Cat::DIRECTION_DEDUCTION, Cat::ASSET, sprintf('Clearance obligation: %s', $item->name), $this->exchangeRates->convert((string) $item->deduction_amount, $fx['rate']), [
                'source_type' => 'clearance_item',
                'source_id' => $item->id,
                'source_amount' => (string) $item->deduction_amount,
                'source_currency' => $sourceCurrency,
                'exchange_rate' => $fx['rate'],
                'exchange_rate_source' => $fx['source_reference'],
                'basis' => 'Deduction recorded on the clearance item',
            ], $currency);
        }

        return $lines;
    }

    /**
     * Salary already paid by CLOSED payroll for days after the termination date. The closed period is
     * only read; the difference is recorded separately and netted here.
     *
     * @return array<int, array<string, mixed>>
     */
    private function payrollImpacts(TerminationCase $case, Employee $employee, CarbonImmutable $to, string $currency): array
    {
        $periods = PayrollPeriod::withoutGlobalScopes()
            ->where('company_id', $case->company_id)
            ->where('status', 'closed')
            ->where('end_date', '>', $to->toDateString())
            ->orderBy('start_date')
            ->get();

        $impacts = [];
        foreach ($periods as $period) {
            $record = PayrollEmployeeRecord::withoutGlobalScopes()
                ->where('company_id', $case->company_id)
                ->where('payroll_period_id', $period->id)
                ->where('employee_id', $employee->id)
                ->first();

            if ($record === null || $record->base_salary_amount === null || Money::compare((string) $record->base_salary_amount, 0) <= 0) {
                continue;
            }

            $periodStart = CarbonImmutable::parse($period->start_date)->startOfDay();
            $periodEnd = CarbonImmutable::parse($period->end_date)->startOfDay();
            $affectedFrom = $periodStart->greaterThan($to->addDay()) ? $periodStart : $to->addDay();
            $affectedDays = (int) $affectedFrom->diffInDays($periodEnd) + 1;
            $periodDays = (int) $periodStart->diffInDays($periodEnd) + 1;

            $amount = Money::round(Money::mul(Money::div((string) $record->base_salary_amount, $periodDays), $affectedDays));
            $fx = $this->exchangeRates->resolve($case->company_id, $record->currency, $currency, $affectedFrom->toDateString());

            $impacts[] = [
                'payroll_period_id' => $period->id,
                'period_label' => $period->period_label,
                'payroll_employee_record_id' => $record->id,
                'affected_from' => $affectedFrom,
                'affected_to' => $periodEnd,
                'affected_days' => $affectedDays,
                'period_days' => $periodDays,
                'amount' => $amount,
                'currency' => $record->currency,
                'amount_settlement' => $this->exchangeRates->convert($amount, $fx['rate']),
                'exchange_rate' => $fx['rate'],
                'exchange_rate_source' => $fx['source_reference'],
                'explanation' => sprintf(
                    'Closed payroll period "%s" paid base salary %s for the whole period; %d of %d day(s) fall after the termination date (%s). Closed payroll is not modified.',
                    $period->period_label, $record->base_salary_amount, $affectedDays, $periodDays, $to->toDateString()
                ),
            ];
        }

        return $impacts;
    }

    /**
     * @param  array{category: string, description: string, amount: string, currency?: string|null}  $manual
     * @return array<string, mixed>
     */
    private function manualLine(int $companyId, array $manual, string $currency, CarbonImmutable $to): array
    {
        $category = $manual['category'];
        $direction = $category === Cat::OTHER_DUE ? Cat::DIRECTION_DUE : Cat::DIRECTION_DEDUCTION;
        $sourceCurrency = $manual['currency'] ?? $currency;
        $fx = $this->exchangeRates->resolve($companyId, $sourceCurrency, $currency, $to->toDateString());

        return $this->line($direction, $category, $manual['description'], $this->exchangeRates->convert(Money::round($manual['amount']), $fx['rate']), [
            'source_type' => 'manual',
            'source_amount' => Money::round($manual['amount']),
            'source_currency' => $sourceCurrency,
            'exchange_rate' => $fx['rate'],
            'exchange_rate_source' => $fx['source_reference'],
            'basis' => 'Manually entered by an authorised user: '.trim((string) ($manual['reason'] ?? '')),
            'is_manual' => true,
            'entitlement_code' => $manual['entitlement_code'] ?? null,
        ], $currency);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function line(string $direction, string $category, string $description, string $amount, array $extra, string $currency): array
    {
        return $extra + [
            'direction' => $direction,
            'category' => $category,
            'description' => $description,
            'amount' => Money::round($amount),
            'currency' => $currency,
            'quantity' => null,
            'source_type' => null,
            'source_id' => null,
            'source_amount' => null,
            'source_currency' => null,
            'exchange_rate' => null,
            'exchange_rate_source' => null,
            'basis' => null,
            'is_manual' => false,
            'entitlement_code' => null,
        ];
    }
}
