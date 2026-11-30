<?php

namespace Database\Seeders;

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Seeds the platform-level role only. Company-owned roles are provisioned
 * separately for each company.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $role = Role::query()->firstOrCreate(
            ['code' => 'platform-admin', 'company_id' => null],
            ['name' => 'Platform Admin', 'status' => 'active'],
        );

        $permissionIds = Permission::query()
            ->whereIn('key', [
                'identity.roles.view',
                'identity.roles.manage',
                'identity.permissions.view',
                'identity.permissions.manage',
                'identity.user_roles.assign',
                'platform.identity.manage',
                'platform.companies.provision',
                'platform.billing.manage',
            ])
            ->pluck('id');

        $role->permissions()->syncWithoutDetaching($permissionIds);
    }
}
