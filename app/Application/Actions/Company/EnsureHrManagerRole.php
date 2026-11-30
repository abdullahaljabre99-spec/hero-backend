<?php

namespace App\Application\Actions\Company;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EnsureHrManagerRole
{
    public function execute(Company $company): Role
    {
        $profile = config('company_hr_manager_role');
        if (! is_array($profile) || ! isset($profile['name'], $profile['code'])) {
            throw new RuntimeException('The company HR manager role profile is invalid.');
        }

        $permissions = Permission::query()
            ->where('status', 'active')
            ->whereNotIn('key', $profile['excluded_permission_keys'] ?? [])
            ->where(function (Builder $query) use ($profile): void {
                foreach ($profile['excluded_permission_prefixes'] ?? [] as $prefix) {
                    $query->where('key', 'not like', $prefix.'%');
                }
            })
            ->orderBy('id')
            ->pluck('id');

        $role = Role::query()->firstOrCreate(
            ['company_id' => $company->id, 'code' => $profile['code']],
            ['name' => $profile['name'], 'status' => 'active'],
        );
        DB::transaction(function () use ($role, $permissions): void {
            $role->permissions()->sync($permissions->all());
            DB::table('role_permission_scopes')
                ->whereIn('role_permission_id', DB::table('role_permissions')
                    ->select('id')
                    ->where('role_id', $role->id))
                ->delete();
        });

        return $role;
    }
}
