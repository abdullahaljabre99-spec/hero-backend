<?php

namespace App\Domain\Lifecycle\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;

/**
 * Historical reporting context (docs/CLAUDE.md §30: "Historical reports must
 * use the correct organizational state for the period"). Derives the
 * organization an employee had on a given date from the append-only
 * employee_organization_histories rows, never by diffing the current
 * snapshot. Payroll/reporting can call this for each side of a mid-period
 * transfer.
 */
class EmployeeOrganizationAsOfService
{
    public const FIELDS = ['branch_id', 'department_id', 'section_id', 'unit_id', 'job_id', 'manager_id'];

    /**
     * @return array{branch_id: ?int, department_id: ?int, section_id: ?int, unit_id: ?int, job_id: ?int, manager_id: ?int}
     */
    public function forDate(Employee $employee, string $date): array
    {
        $histories = EmployeeOrganizationHistory::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->orderBy('effective_date')
            ->orderBy('id')
            ->get();

        if ($histories->isEmpty()) {
            return $this->snapshot($employee);
        }

        // Start from the organization BEFORE the earliest recorded change,
        // then replay every change effective on or before the date.
        $first = $histories->first();
        $state = [];
        foreach (self::FIELDS as $field) {
            $state[$field] = $first->{'previous_'.$field};
        }

        foreach ($histories as $history) {
            if ($history->effective_date->toDateString() > $date) {
                break;
            }

            foreach (self::FIELDS as $field) {
                $state[$field] = $history->{'new_'.$field};
            }
        }

        return $state;
    }

    /**
     * @return array<string, ?int>
     */
    private function snapshot(Employee $employee): array
    {
        $state = [];
        foreach (self::FIELDS as $field) {
            $state[$field] = $employee->{$field};
        }

        return $state;
    }
}
