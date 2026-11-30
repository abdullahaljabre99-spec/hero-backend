<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollSetting;
use App\Domain\Payroll\Support\Money;

/**
 * Spec §37 warning categories: employee without salary, employee without
 * attendance, abnormal salary, unapproved overtime and loan without
 * repayment plan are implemented (the first four and the last in
 * PayrollCalculationService / here).
 *
 * "Incomplete deduction" is intentionally NOT implemented: the references
 * name it but do not define what makes a deduction "complete", and no rule
 * is invented here. It is recorded as an open ambiguity.
 */
class PayrollWarningService
{
    /**
     * @param  array<int, array{type: string, message: string}>  $calculationWarnings  from PayrollCalculationService
     * @return array<int, array{type: string, message: string, blocks_approval: bool}>
     */
    public function resolve(
        array $calculationWarnings,
        PayrollSetting $settings,
        string $newNetAmount,
        ?string $previousNetAmount,
    ): array {
        $resolved = [];

        foreach ($calculationWarnings as $warning) {
            $resolved[] = $warning + ['blocks_approval' => $this->blocks($warning['type'], $settings)];
        }

        if ($previousNetAmount !== null && (float) $previousNetAmount > 0) {
            $variancePercent = abs((float) Money::div(
                Money::mul(Money::sub($newNetAmount, $previousNetAmount), 100),
                $previousNetAmount
            ));

            if ($variancePercent > (float) $settings->abnormal_salary_variance_percent) {
                $resolved[] = [
                    'type' => 'abnormal_salary_variance',
                    'message' => sprintf(
                        'Net pay changed by %.1f%% compared to the previous period (threshold: %d%%).',
                        $variancePercent,
                        $settings->abnormal_salary_variance_percent
                    ),
                    'blocks_approval' => $this->blocks('abnormal_salary_variance', $settings),
                ];
            }
        }

        return $resolved;
    }

    public function previousNetAmount(PayrollEmployeeRecord $currentRecord): ?string
    {
        $currentRecord->loadMissing('period');

        $previousPeriod = PayrollPeriod::forCompany($currentRecord->company_id)
            ->where('end_date', '<', $currentRecord->period->start_date)
            ->orderByDesc('end_date')
            ->first();

        if ($previousPeriod === null) {
            return null;
        }

        $previous = PayrollEmployeeRecord::forCompany($currentRecord->company_id)
            ->where('employee_id', $currentRecord->employee_id)
            ->where('payroll_period_id', $previousPeriod->id)
            ->first();

        return $previous?->net_amount !== null ? (string) $previous->net_amount : null;
    }

    private function blocks(string $type, PayrollSetting $settings): bool
    {
        return match ($type) {
            'employee_without_salary' => $settings->block_on_missing_salary,
            'employee_without_attendance' => $settings->block_on_missing_attendance,
            'abnormal_salary_variance' => $settings->block_on_abnormal_salary,
            'unapproved_overtime_pending' => $settings->block_on_unapproved_overtime,
            'loan_without_repayment_plan' => $settings->block_on_loan_without_repayment_plan,
            default => false,
        };
    }
}
