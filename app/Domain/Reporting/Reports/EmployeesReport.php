<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use Carbon\CarbonImmutable;

/**
 * Employee roster with the organization the employee had on the as-of date
 * (`to`, default: today). Includes employees whose hire_date is on/before the
 * as-of date or unset. `status` filters the CURRENT employees.status: no
 * effective-dated employee status exists, so a historical status is not
 * reconstructed. No salary fields are exposed.
 */
class EmployeesReport extends BaseReport
{
    public function key(): string
    {
        return 'employees';
    }

    public function extraPermissions(): array
    {
        return ['employees.view'];
    }

    public function usesPeriod(): bool
    {
        return false;
    }

    public function groupColumns(): array
    {
        return ['status'];
    }

    public function metrics(): array
    {
        return [];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $asOf = $filters->to ?? now()->toDateString();

        $q = $this->visibleEmployees($companyId, $filters, $scope)->addSelect('employees.status');
        $q->where(fn ($w) => $w->whereNull('employees.hire_date')->orWhere('employees.hire_date', '<', CarbonImmutable::parse($asOf)->addDay()->toDateString()));

        if ($filters->status !== null) {
            $q->where('employees.status', $filters->status);
        }

        foreach ($q->orderBy('employees.id')->cursor() as $row) {
            yield ['employee_id' => (int) $row->id, 'date' => $asOf, 'group' => ['status' => (string) $row->status], 'metrics' => []];
        }
    }
}
