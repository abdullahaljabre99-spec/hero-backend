<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

abstract class BaseReport implements ReportDefinition
{
    public function extraPermissions(): array
    {
        return [];
    }

    public function usesPeriod(): bool
    {
        return true;
    }

    public function groupColumns(): array
    {
        return [];
    }

    /** Inclusive [from, to] day range, safe whether the column holds a date or a datetime. */
    protected function inPeriod(Builder $q, string $column, ReportFilters $filters): Builder
    {
        return $q->where($column, '>=', $filters->from)
            ->where($column, '<', CarbonImmutable::parse($filters->to)->addDay()->toDateString());
    }

    /**
     * `employee_id IN (visible employees)` for a fact table. Company isolation,
     * the user's data scope and the employee filter are applied once, here, so
     * every report (and the export of it) is restricted identically.
     */
    protected function visibleEmployees(int $companyId, ReportFilters $filters, EmployeeScope $scope): Builder
    {
        $q = DB::table('employees')->where('employees.company_id', $companyId)->select('employees.id');

        if ($filters->employeeId !== null) {
            $q->where('employees.id', $filters->employeeId);
        }

        return $scope->constrain($q, 'employees.');
    }
}
