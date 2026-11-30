<?php

namespace App\Policies\Concerns;

use App\Domain\Identity\Models\User;

/**
 * Company operations require matching membership and a company-scoped permission.
 * Platform access must be opted into explicitly by non-HR operations that need it.
 */
trait EnforcesCompanyPermission
{
    protected function allowedFor(User $user, ?int $companyId, string $permission, bool $allowPlatform = false): bool
    {
        if ($allowPlatform && $user->hasPermission('platform.identity.manage')) {
            return true;
        }

        if ($companyId === null) {
            return false;
        }

        return $user->company_id === $companyId
            && $user->hasPermission($permission, $companyId);
    }
}
