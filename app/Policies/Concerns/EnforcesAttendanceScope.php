<?php

namespace App\Policies\Concerns;

use App\Domain\Company\Context\CompanyContext;
use App\Domain\Identity\Models\User;

/**
 * Permission gate for the Attendance and Shift modules (least privilege, fail closed).
 *
 * Membership of a company never implies any of these abilities: the user must belong to the record's
 * company AND hold the named permission in it. Class-level abilities (list/create) have no record, so
 * the company is taken from the request's bound CompanyContext (set by ResolveCompanyContext); no
 * context means deny. Platform access must be opted into explicitly and is not enabled for attendance
 * or shift operations.
 */
trait EnforcesAttendanceScope
{
    use EnforcesCompanyPermission;

    /** @param  list<string>  $permissions any one suffices */
    protected function canInCompany(User $user, ?int $companyId, array $permissions, bool $allowPlatform = false): bool
    {
        foreach ($permissions as $permission) {
            if ($this->allowedFor($user, $companyId, $permission, $allowPlatform)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $permissions */
    protected function canInRequestCompany(User $user, array $permissions, bool $allowPlatform = false): bool
    {
        $context = app()->bound(CompanyContext::class) ? app(CompanyContext::class) : null;

        return $this->canInCompany($user, $context?->companyId(), $permissions, $allowPlatform);
    }
}
