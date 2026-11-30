<?php

use App\Domain\Identity\Models\Permission;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionSeeder::class)->run();
        $permissionIds = Permission::query()->whereIn('key', ['training.view', 'training.manage'])->pluck('id');
        $roleCode = config('company_hr_manager_role.code');

        if ($roleCode) {
            DB::table('roles')->where('code', $roleCode)->whereNotNull('company_id')->orderBy('id')->get(['id'])->each(
                fn ($role) => $permissionIds->each(fn ($permissionId) => DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $role->id,
                    'permission_id' => $permissionId,
                ])),
            );
        }
    }

    public function down(): void
    {
        // Keep permission assignments in place to avoid revoking grants already in use.
    }
};
