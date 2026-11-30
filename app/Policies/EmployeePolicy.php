<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesOperationPermissions;

/**
 * Employees: explicit permissions per operation. Pay fields (current_salary / salary_currency) are
 * separately gated — creating or changing them needs `employees.pay.manage`, and they are only
 * exposed to holders of `employees.pay.view` / `employees.pay.manage`.
 */
class EmployeePolicy
{
    use EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        return $this->canAccessScope($user, 'employees.view');
    }

    public function view(User $user, ?Employee $employee = null): bool
    {
        return $employee !== null && $this->canAccessScope($user, 'employees.view', $employee);
    }

    public function create(User $user): bool
    {
        if (! $this->canOperate($user, 'employees.create', null, false)) {
            return false;
        }

        $companyId = $this->routeCompanyId();
        if ($companyId === null) {
            return false;
        }

        $access = app(ReportAccess::class);
        return $access->hasEmployeeCreationDestinationScope($user, $companyId, 'employees.create');
    }

    public function update(User $user, ?Employee $employee = null): bool
    {
        return $employee !== null && $this->canAccessScope($user, 'employees.update', $employee);
    }

    public function delete(User $user, ?Employee $employee = null): bool
    {
        return false; // no HTTP surface: off-boarding is the Termination module's job
    }

    public function transfer(User $user, ?Employee $employee = null): bool
    {
        return $employee !== null && $this->canAccessScope($user, 'employees.transfer', $employee);
    }

    public function viewPay(User $user, ?Employee $employee = null): bool
    {
        return $employee !== null
            && $this->canAccessScope($user, ['employees.pay.view', 'employees.pay.manage'], $employee);
    }

    public function managePay(User $user, Employee|string|null $employee = null): bool
    {
        return $this->canAccessScope(
            $user,
            'employees.pay.manage',
            $employee instanceof Employee ? $employee : null
        );
    }

    public function manageLifecycle(User $user, Employee|string|null $employee = null): bool
    {
        return $this->canAccessScope(
            $user,
            'employees.lifecycle.manage',
            $employee instanceof Employee ? $employee : null
        );
    }

    private function canAccessScope(User $user, string|array $permissions, ?Employee $employee = null): bool
    {
        $companyId = $employee?->company_id ?? $this->routeCompanyId();
        if ($companyId === null) {
            return false;
        }

        foreach ((array) $permissions as $permission) {
            if (! $this->canOperate($user, $permission, $employee?->company_id, false)) {
                continue;
            }

            $access = app(ReportAccess::class);
            if (! $access->hasScope($user, $companyId, $permission)) {
                continue;
            }

            if ($employee === null) {
                return true;
            }

            if ($access->canSeeEmployee($user, $companyId, $permission, $employee->id)) {
                return true;
            }
        }

        return false;
    }
}
