<?php

namespace App\Policies\Concerns;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Application\Services\Reporting\ReportAccess;

/**
 * Payroll access requires a payroll-specific permission assigned within
 * the user's own company. Platform permissions do not grant access to
 * company payroll data.
 */
trait EnforcesPayrollScope
{
    protected function payrollCompanyId(User $user, ?Company $company): ?int
    {
        return $company?->id ?? $user->company_id;
    }

    protected function canManagePayroll(User $user, ?int $companyId, string $permission): bool
    {
        if ($companyId === null) {
            return false;
        }

        return $user->company_id === $companyId
            && app(ReportAccess::class)->hasScope($user, $companyId, $permission);
    }

    protected function canManagePayrollEmployee(
        User $user,
        ?int $companyId,
        string $permission,
        ?int $employeeId,
    ): bool {
        return $companyId !== null
            && $employeeId !== null
            && $user->company_id === $companyId
            && app(ReportAccess::class)->canSeeEmployeeWithinAnyGrantedPermission(
                $user,
                $companyId,
                [$permission],
                $employeeId,
            );
    }
}
