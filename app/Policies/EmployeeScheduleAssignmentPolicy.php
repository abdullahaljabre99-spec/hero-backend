<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesAttendanceScope;
use Illuminate\Support\Facades\DB;

class EmployeeScheduleAssignmentPolicy
{
    use EnforcesAttendanceScope;

    public function viewAny(User $user, Employee $employee): bool
    {
        return $this->canAccessEmployee($user, $employee, [
            'shifts.view',
            'shifts.assignments.manage',
        ]);
    }

    public function create(User $user, Employee $employee): bool
    {
        return $this->canAccessEmployee($user, $employee, ['shifts.assignments.manage']);
    }

    /**
     * Assignment history and mutations are employee-scoped, unlike schedule definitions.
     *
     * @param  list<string>  $permissions
     */
    private function canAccessEmployee(User $user, Employee $employee, array $permissions): bool
    {
        $access = app(ReportAccess::class);

        foreach ($permissions as $permission) {
            if (! $this->canInCompany($user, $employee->company_id, [$permission], false)) {
                continue;
            }

            $scope = $access->scopeFor($user, $employee->company_id, $permission);
            if ($scope->companyWide) {
                return true;
            }
            if (! $scope->companyWide
                && $scope->constrain(
                    DB::table('employees')->where('employees.company_id', $employee->company_id),
                    'employees.',
                )->where('employees.id', $employee->id)->exists()) {
                return true;
            }
        }

        return false;
    }
}
