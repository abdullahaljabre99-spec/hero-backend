<?php

namespace App\Application\Services\Identity;

use App\Domain\Identity\Models\Role;
use Illuminate\Validation\ValidationException;

class PlatformAdminGuard
{
    public function ensureAnotherActiveAdministrator(
        ?int $excludingUserId = null,
        ?int $excludingRoleId = null,
        string $errorField = 'role',
    ): void {
        $anotherAdminExists = Role::query()
            ->whereNull('company_id')
            ->where('status', 'active')
            ->when($excludingRoleId !== null, fn ($query) => $query->where('id', '<>', $excludingRoleId))
            ->whereHas('permissions', fn ($query) => $query->where('permissions.key', 'platform.identity.manage'))
            ->whereHas('users', fn ($query) => $query
                ->where('users.status', 'active')
                ->whereNull('user_roles.company_id')
                ->when($excludingUserId !== null, fn ($query) => $query->where('users.id', '<>', $excludingUserId)))
            ->exists();

        if (! $anotherAdminExists) {
            throw ValidationException::withMessages([
                $errorField => 'Keep at least one active platform administrator assigned before removing this access.',
            ]);
        }
    }
}
