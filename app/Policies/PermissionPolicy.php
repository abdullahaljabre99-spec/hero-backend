<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;

/**
 * The permission catalog is platform-wide reference data. Reading it requires an explicit identity
 * permission (held through a role in the actor's own company) or platform authorization; being
 * authenticated is not enough. Writing it is a platform-only operation.
 */
class PermissionPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canRead($user);
    }

    public function view(User $user): bool
    {
        return $this->canRead($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('platform.identity.manage');
    }

    public function update(User $user): bool
    {
        return $user->hasPermission('platform.identity.manage');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermission('platform.identity.manage');
    }

    private function canRead(User $user): bool
    {
        if ($user->hasPermission('platform.identity.manage')) {
            return true;
        }

        if ($user->company_id === null) {
            return false;
        }

        return $user->hasPermission('identity.permissions.view', $user->company_id)
            || $user->hasPermission('identity.permissions.manage', $user->company_id)
            || $user->hasPermission('identity.roles.manage', $user->company_id);
    }
}
