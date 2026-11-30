<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §21 "Opening / preparing period".
 */
class OpenPayrollPeriodAction
{
    /**
     * @throws PayrollValidationException
     */
    public function execute(Company $company, string $periodLabel, string $startDate, ?string $endDate, ?string $paymentDate, ?string $currency, int $createdByUserId): PayrollPeriod
    {
        if ($endDate !== null && $endDate < $startDate) {
            throw PayrollValidationException::invalidDateRange();
        }

        $endDate ??= $startDate;

        $overlapping = PayrollPeriod::forCompany($company->id)
            ->where('start_date', '<=', $endDate)
            ->where('end_date', '>=', $startDate)
            ->exists();

        if ($overlapping) {
            throw PayrollValidationException::periodAlreadyExists();
        }

        return DB::transaction(fn () => PayrollPeriod::create([
            'company_id' => $company->id,
            'period_label' => $periodLabel,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'payment_date' => $paymentDate,
            'currency' => $currency ?? $company->settings?->default_currency ?? 'USD',
            'status' => 'open',
            'created_by_user_id' => $createdByUserId,
        ]));
    }
}
