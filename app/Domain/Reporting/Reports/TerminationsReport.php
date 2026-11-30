<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Illuminate\Support\Facades\DB;

/**
 * Termination cases whose effective_date falls in the period. status filters termination_cases.status. No resignation/termination split is derived: the reason taxonomy is company-configured and has no documented mapping.
 */
class TerminationsReport extends BaseReport
{
    public function key(): string
    {
        return 'terminations';
    }

    public function extraPermissions(): array
    {
        return ['terminations.view'];
    }

    public function groupColumns(): array
    {
        return ['status'];
    }

    public function metrics(): array
    {
        return ['cases' => 'int'];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $q = DB::table('termination_cases')
            ->where('company_id', $companyId)
            ->whereIn('employee_id', $this->visibleEmployees($companyId, $filters, $scope))
            ->select('employee_id', 'effective_date', 'status');
        $this->inPeriod($q, 'effective_date', $filters);

        if ($filters->status !== null) {
            $q->where('status', $filters->status);
        }

        foreach ($q->orderBy('id')->cursor() as $r) {
            yield [
                'employee_id' => (int) $r->employee_id,
                'date' => substr((string) $r->effective_date, 0, 10),
                'group' => ['status' => (string) $r->status],
                'metrics' => ['cases' => 1],
            ];
        }
    }
}
