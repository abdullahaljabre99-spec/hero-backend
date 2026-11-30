<?php

namespace App\Policies\Concerns;

use App\Domain\Company\Context\CompanyContext;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;

/**
 * Operation-level authorization for the company-scoped modules that used to rely on the blanket
 * AllowsAuthenticatedUsers trait (employees, organization structure, holidays, leave, overtime,
 * company settings).
 *
 * Rules (fail closed):
 *  - Tenant isolation is a separate layer: the actor must belong to the company in play.
 *  - Role/permission authorization is a second, independent layer: membership of a company never
 *    implies any operation. The actor must hold one of the named permissions inside that company.
 *    Platform access is available only when an operation explicitly opts into it.
 *  - When both a record's company and the request's route company are known they must agree;
 *    a mismatch is denied rather than trusted.
 *  - No company can be established -> deny.
 */
trait EnforcesOperationPermissions
{
    use EnforcesCompanyPermission;

    /** @param  string|list<string>  $permissions any one suffices */
    protected function canOperate(
        User $user,
        string|array $permissions,
        ?int $recordCompanyId = null,
        bool $allowPlatform = false
    ): bool
    {
        $routeCompanyId = $this->routeCompanyId();

        if ($recordCompanyId !== null && $routeCompanyId !== null && $recordCompanyId !== $routeCompanyId) {
            return false;
        }

        $companyId = $recordCompanyId ?? $routeCompanyId;

        foreach ((array) $permissions as $permission) {
            if ($this->allowedFor($user, $companyId, $permission, $allowPlatform)) {
                return true;
            }
        }

        return false;
    }

    /** The company named by the current request's route (model- or id-bound), else the bound context. */
    protected function routeCompanyId(): ?int
    {
        $parameter = request()->route()?->parameter('company');

        if ($parameter instanceof Company) {
            return $parameter->id;
        }

        if (is_numeric($parameter)) {
            return (int) $parameter;
        }

        if (app()->bound(CompanyContext::class)) {
            return app(CompanyContext::class)->companyId();
        }

        return null;
    }

    /** True when the actor's linked employee record is the subject of the record being decided. */
    protected function isOwnEmployeeRecord(User $user, mixed $employeeId): bool
    {
        return $user->employee_id !== null
            && $employeeId !== null
            && (int) $user->employee_id === (int) $employeeId;
    }
}
