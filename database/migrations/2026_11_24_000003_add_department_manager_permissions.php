<?php

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(\Database\Seeders\PermissionSeeder::class)->run();

        $permissionIds = Permission::query()
            ->whereIn('key', [
                'organization.view',
                'leave.balances.view',
                'overtime.results.view',
            ])
            ->where('status', 'active')
            ->pluck('id');

        Role::query()
            ->where('code', 'system-department-manager')
            ->orWhere('code', 'like', 'system-department-manager-%')
            ->eachById(function (Role $role) use ($permissionIds): void {
                $role->permissions()->syncWithoutDetaching($permissionIds->all());
            });
    }

    public function down(): void
    {
        // Keep customized department-manager permission sets.
    }
};
