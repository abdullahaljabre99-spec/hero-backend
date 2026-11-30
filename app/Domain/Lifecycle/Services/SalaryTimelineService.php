<?php

namespace App\Domain\Lifecycle\Services;

use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Models\Promotion;
use App\Domain\Lifecycle\Models\SalaryChange;
use App\Domain\Lifecycle\Models\SalaryChangeRequest;
use Illuminate\Support\Facades\DB;

/**
 * Read-only view over the salary-affecting operations of one employee.
 * Used to refuse an execution that would rewrite an already-recorded later
 * salary event (historical execution must not break earlier history).
 */
class SalaryTimelineService
{
    /**
     * Latest effective date among EXECUTED salary changes and executed
     * promotions that carried a salary, ignoring the operation being
     * executed itself.
     */
    public function latestExecutedEffectiveDate(int $companyId, int $employeeId, ?int $exceptSalaryChangeRequestId = null, ?int $exceptPromotionId = null): ?string
    {
        $change = SalaryChange::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('status', SalaryChange::STATUS_EXECUTED)
            ->when($exceptSalaryChangeRequestId, fn ($q) => $q->where('salary_change_request_id', '!=', $exceptSalaryChangeRequestId))
            ->max('effective_date');

        $promotion = Promotion::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('status', LifecycleRequestStatus::Executed->value)
            ->whereNotNull('new_salary')
            ->when($exceptPromotionId, fn ($q) => $q->where('id', '!=', $exceptPromotionId))
            ->max('effective_date');

        $dates = array_filter([$change, $promotion]);

        return $dates === [] ? null : substr((string) max($dates), 0, 10);
    }

    /**
     * True if the employee already has another OPEN (draft/submitted/approved)
     * salary-affecting operation on the same effective date.
     */
    public function hasOpenOperationOn(int $companyId, int $employeeId, string $effectiveDate, ?int $exceptSalaryChangeRequestId = null, ?int $exceptPromotionId = null): bool
    {
        $openRequests = SalaryChangeRequest::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', LifecycleRequestStatus::openValues())
            ->whereDate('effective_date', $effectiveDate)
            ->when($exceptSalaryChangeRequestId, fn ($q) => $q->where('id', '!=', $exceptSalaryChangeRequestId))
            ->pluck('id');

        if ($openRequests->isNotEmpty() && DB::table('salary_changes')
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereIn('salary_change_request_id', $openRequests)
            ->exists()) {
            return true;
        }

        return Promotion::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->whereNotNull('new_salary')
            ->whereIn('status', LifecycleRequestStatus::openValues())
            ->whereDate('effective_date', $effectiveDate)
            ->when($exceptPromotionId, fn ($q) => $q->where('id', '!=', $exceptPromotionId))
            ->exists();
    }
}
