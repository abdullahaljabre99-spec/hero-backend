<?php

namespace App\Domain\Lifecycle\Enums;

/** docs/WORKFLOWS.md §13: one employee, multiple employees, department, all eligible. */
enum SalaryChangeTargetScope: string
{
    case Employees = 'employees';
    case Department = 'department';
    case AllEligible = 'all_eligible';
}
