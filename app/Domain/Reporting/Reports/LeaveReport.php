<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Illuminate\Support\Facades\DB;

/**
 * Leave requests whose start_date falls in the period (a request is counted
 * once, on its start date, with its full persisted number_of_days; it is not
 * pro-rated across periods). `status` filters leave_requests.status and is
 * also a grouping column so totals are never mixed across statuses.
 */
class LeaveReport extends BaseReport
{
    public function key(): string
    {
        return 'leave';
    }

    public function extraPermissions(): array
    {
        return ['leave.requests.view'];
    }

    public function groupColumns(): array
    {
        return ['status'];
    }

    public function metrics(): array
    {
        return ['requests' => 'int', 'days' => 'money'];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $q = DB::table('leave_requests')
            ->where('company_id', $companyId)
            ->whereIn('employee_id', $this->visibleEmployees($companyId, $filters, $scope))
            ->select('employee_id', 'start_date', 'status', 'number_of_days');
        $this->inPeriod($q, 'start_date', $filters);

        if ($filters->status !== null) {
            $q->where('status', $filters->status);
        }

        foreach ($q->orderBy('id')->cursor() as $r) {
            yield [
                'employee_id' => (int) $r->employee_id,
                'date' => substr((string) $r->start_date, 0, 10),
                'group' => ['status' => (string) $r->status],
                'metrics' => ['requests' => 1, 'days' => (string) $r->number_of_days],
            ];
        }
    }
}
