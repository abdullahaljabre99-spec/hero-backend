<?php

namespace App\Policies;

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesIdentityScope;
use App\Policies\Concerns\EnforcesOperationPermissions;

class RolePolicy
{
    use EnforcesIdentityScope, EnforcesOperationPermissions;

    /** Company-role listing is identity administration: company permission or explicit platform access. */
    public function viewAny(User $user): bool
    {
        return $this->canOperate($user, ['identity.roles.view', 'identity.roles.manage'], allowPlatform: true);
    }

    /** Platform-wide role metadata (company_id NULL) is visible to platform administrators only. */
    public function viewAnyPlatform(User $user): bool
    {
        return $user->hasPermission('platform.identity.manage');
    }

    public function view(User $user, Role $role): bool
    {
        return $this->canManageIdentity($user, $role->company_id, 'identity.roles.view')
            || $this->canManageIdentity($user, $role->company_id, 'identity.roles.manage');
    }

    public function create(User $user): bool
    {
        // Company scope is validated per-request in the Form Request /
        // controller (which company the role is being created for);
        // this just gates that the user has SOME identity-management
        // capability at all.
        return $user->hasPermission('platform.identity.manage')
            || $user->hasPermission('identity.roles.manage', $user->company_id);
    }

    public function update(User $user, Role $role): bool
    {
        return $this->canManageIdentity($user, $role->company_id, 'identity.roles.manage');
    }

    public function delete(User $user, Role $role): bool
    {
        return ! $this->isSystemManaged($role)
            && $this->canManageIdentity($user, $role->company_id, 'identity.roles.manage');
    }

    /**
     * Creating a platform-level role (company_id NULL) is a platform action: the company-level
     * `identity.roles.manage` that satisfies create() must never be enough.
     */
    public function createPlatform(User $user): bool
    {
        return $user->hasPermission('platform.identity.manage');
    }

    public function viewPlatform(User $user, Role $role): bool
    {
        return $role->company_id === null
            && $user->hasPermission('platform.identity.manage');
    }

    public function updatePlatform(User $user, Role $role): bool
    {
        return $role->company_id === null
            && $user->hasPermission('platform.identity.manage');
    }

    public function deletePlatform(User $user, Role $role): bool
    {
        return $role->company_id === null
            && $user->hasPermission('platform.identity.manage');
    }

    /**
     * Platform roles may only receive identity and platform grants, and an administrator
     * cannot delegate a permission they do not themselves hold.
     *
     * @param  array<int, string>  $permissionKeys
     */
    public function syncPlatformPermissions(User $user, Role $role, array $permissionKeys): bool
    {
        if ($role->company_id !== null || ! $user->hasPermission('platform.identity.manage')) {
            return false;
        }

        foreach ($permissionKeys as $permissionKey) {
            if (
                (! str_starts_with($permissionKey, 'platform.')
                    && ! str_starts_with($permissionKey, 'identity.'))
                || ! $user->hasPermission($permissionKey)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Replacing a role's permission set. On top of update(): a `platform.*` permission may only be
     * placed on a platform role, and only by a platform administrator — never on a company role.
     *
     * @param  array<int, string>  $permissionKeys  keys of the permissions being assigned
     */
    public function syncPermissions(User $user, Role $role, array $permissionKeys): bool
    {
        if (! $this->update($user, $role)) {
            return false;
        }

        $touchesPlatform = collect($permissionKeys)->contains(fn (string $key) => str_starts_with($key, 'platform.'));

        return ! $touchesPlatform
            || ($role->company_id === null && $user->hasPermission('platform.identity.manage'));
    }

    private function isSystemManaged(Role $role): bool
    {
        return str_starts_with($role->code, 'system-');
    }
}
