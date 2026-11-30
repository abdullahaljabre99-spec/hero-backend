<?php

namespace App\Domain\FinancialRequest\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestSetting;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\Payroll\Support\Money;
use Carbon\Carbon;

/**
 * docs/CLAUDE.md §25 / docs/MODULES.md §22 / docs/WORKFLOWS.md §12
 * "Eligibility inputs". Every check reads from FinancialRequestSetting
 * and only fires when the company actually configured it — nothing here
 * is a universal HERO rule (ADR-32), in particular
 * `block_if_active_liability` which defaults to false.
 */
class FinancialRequestEligibilityService
{
    /** @return array<int, string> violation reasons; empty = eligible */
    public function check(Employee $employee, string $amount, ?FinancialRequest $excluding = null, ?string $currency = null): array
    {
        $settings = FinancialRequestSetting::forCompany($employee->company_id)->first();
        $reasons = [];

        if ($settings === null) {
            return $reasons; // no policy configured -> nothing to enforce
        }

        if ($settings->require_active_employment && $employee->status !== 'active') {
            $reasons[] = 'Employee is not in active employment.';
        }

        if ($settings->minimum_service_months !== null && $employee->hire_date !== null) {
            $months = Carbon::parse($employee->hire_date)->diffInMonths(now());
            if ($months < $settings->minimum_service_months) {
                $reasons[] = sprintf('Minimum service duration of %d months not met.', $settings->minimum_service_months);
            }
        }

        if ($settings->minimum_amount !== null && Money::compare($amount, (string) $settings->minimum_amount) < 0) {
            $reasons[] = sprintf('Amount is below the minimum of %s.', $settings->minimum_amount);
        }

        if ($settings->maximum_amount !== null && Money::compare($amount, (string) $settings->maximum_amount) > 0) {
            $reasons[] = sprintf('Amount exceeds the maximum of %s.', $settings->maximum_amount);
        }

        if ($settings->currency !== null && $currency !== null && strtoupper($currency) !== $settings->currency) {
            $reasons[] = sprintf('Request currency must be %s.', $settings->currency);
        }

        if ($settings->block_if_active_liability) {
            $hasActiveLiability = Liability::forCompany($employee->company_id)
                ->where('employee_id', $employee->id)
                ->whereIn('status', [LiabilityStatus::Active->value, LiabilityStatus::PartiallyPaid->value, LiabilityStatus::Overdue->value])
                ->exists();

            if ($hasActiveLiability) {
                $reasons[] = 'Employee has an existing active financial liability.';
            }
        }

        if ($settings->max_open_requests !== null) {
            $openCount = FinancialRequest::forCompany($employee->company_id)
                ->where('employee_id', $employee->id)
                ->whereNotIn('status', [
                    FinancialRequestStatus::Rejected->value,
                    FinancialRequestStatus::Cancelled->value,
                    FinancialRequestStatus::FullyPaid->value,
                ])
                ->when($excluding, fn ($q) => $q->whereKeyNot($excluding->id))
                ->count();

            if ($openCount >= $settings->max_open_requests) {
                $reasons[] = sprintf('Employee already has %d open financial request(s), the maximum allowed.', $openCount);
            }
        }

        return $reasons;
    }
}
