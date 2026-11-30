<?php

namespace App\Domain\Notification\Services;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves "everyone in this company who holds permission X" — the audience of
 * a notification that is permission-dependent (docs/WORKFLOWS.md §24).
 */
class PermissionAudienceResolver
{
    /**
     * @return list<int>
     */
    public function userIdsWithPermission(int $companyId, string $permissionKey): array
    {
        return $this->queryUsersWithPermission($companyId, $permissionKey)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return Builder<User>
     */
    public function queryUsersWithPermission(int $companyId, string $permissionKey): Builder
    {
        return User::query()
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->whereHas('roles', fn ($roles) => $roles
                ->where('roles.status', 'active')
                ->where('user_roles.company_id', $companyId)
                ->whereHas('permissions', fn ($p) => $p->where('key', $permissionKey)));
    }

    /**
     * Active user accounts linked to the given employees of this company.
     *
     * @param  list<int>  $employeeIds
     * @return list<int>
     */
    public function userIdsForEmployees(int $companyId, array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return User::query()
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->whereIn('employee_id', $employeeIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
