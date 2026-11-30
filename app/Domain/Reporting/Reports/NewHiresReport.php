<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;

/**
 * Employees whose hire_date falls within the period. status filters the
 * CURRENT employees.status (no historical employee status exists).
 */
class NewHiresReport extends BaseReport
{
    public function key(): string
    {
        return 'new_hires';
    }

    public function extraPermissions(): array
    {
        return ['employees.view'];
    }

    public function groupColumns(): array
    {
        return ['status'];
    }

    public function metrics(): array
    {
        return ['hires' => 'int'];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $q = $this->visibleEmployees($companyId, $filters, $scope)
            ->addSelect('employees.status', 'employees.hire_date');
        $this->inPeriod($q, 'employees.hire_date', $filters);

        if ($filters->status !== null) {
            $q->where('employees.status', $filters->status);
        }

        foreach ($q->orderBy('employees.id')->cursor() as $r) {
            yield [
                'employee_id' => (int) $r->id,
                'date' => substr((string) $r->hire_date, 0, 10),
                'group' => ['status' => (string) $r->status],
                'metrics' => ['hires' => 1],
            ];
        }
    }
}
