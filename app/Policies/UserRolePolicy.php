<?php

namespace App\Policies;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesIdentityScope;

class UserRolePolicy
{
    use EnforcesIdentityScope;

    public function viewPlatformRoles(User $user, User $target): bool
    {
        return $user->hasPermission('platform.identity.manage');
    }

    /**
     * Can $user assign/remove $role for someone within $companyId?
     *
     * Anti-escalation: a company-scoped actor can never satisfy the
     * platform branch of canManageIdentity(), so they can never assign a
     * platform role ($role->company_id === null) — only a genuine
     * platform admin can. Cross-company assignment is impossible because
     * the company branch requires $user->company_id === $companyId.
     */
    public function assign(User $user, Role $role, ?int $companyId, ?User $target = null): bool
    {
        if ($role->company_id === null) {
            return $user->hasPermission('platform.identity.manage');
        }

        if ($role->company_id !== $companyId) {
            return false;
        }

        // The target of a company-scoped assignment must belong to that same company.
        if ($target !== null && (int) $target->company_id !== (int) $companyId) {
            return false;
        }

        return $this->canManageIdentity($user, $companyId, 'identity.user_roles.assign');
    }
}
