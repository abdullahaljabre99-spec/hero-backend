<?php

namespace App\Domain\Overtime\Services;

use App\Domain\Overtime\Exceptions\OvertimeValidationException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * docs/WORKFLOWS.md §11 assignment data validation, mirroring the exact
 * `assertEmployeeActive` discipline already established by
 * App\Domain\Leave\Services\LeaveEligibilityService: reads `employees`
 * directly via the query builder for the employee-active check (defensive
 * against either `status` or `employment_status` naming), and validates
 * the documented invalid-date-range rule.
 */
class OvertimeEligibilityService
{
    /**
     * @throws OvertimeValidationException
     */
    public function assertEligible(int $companyId, int $employeeId, Carbon $date, string $startTime, string $endTime): void
    {
        $this->assertEmployeeActive($companyId, $employeeId);

        $start = Carbon::parse($date->toDateString().' '.$startTime);
        $end = Carbon::parse($date->toDateString().' '.$endTime);

        if ($end->equalTo($start)) {
            throw OvertimeValidationException::invalidTimeRange();
        }

        if ($end->lt($start)) {
            // Overnight assignments spanning midnight are represented by
            // an end_time earlier than start_time; treat that as the next
            // calendar day rather than rejecting it outright.
            $end->addDay();
        }
    }

    public function expectedMinutes(Carbon $date, string $startTime, string $endTime): int
    {
        $start = Carbon::parse($date->toDateString().' '.$startTime);
        $end = Carbon::parse($date->toDateString().' '.$endTime);

        if ($end->lt($start)) {
            $end->addDay();
        }

        return (int) $start->diffInMinutes($end);
    }

    private function assertEmployeeActive(int $companyId, int $employeeId): void
    {
        $statusColumn = collect(['status', 'employment_status'])
            ->first(fn ($column) => Schema::hasColumn('employees', $column));

        $exists = DB::table('employees')->where('company_id', $companyId)->where('id', $employeeId)->exists();

        if (! $exists) {
            throw OvertimeValidationException::employeeNotActive();
        }

        if ($statusColumn === null) {
            return;
        }

        $isActive = DB::table('employees')
            ->where('company_id', $companyId)
            ->where('id', $employeeId)
            ->where(function ($query) use ($statusColumn) {
                $query->whereNull($statusColumn)->orWhereNotIn($statusColumn, ['terminated', 'resigned', 'suspended', 'inactive']);
            })
            ->exists();

        if (! $isActive) {
            throw OvertimeValidationException::employeeNotActive();
        }
    }
}
