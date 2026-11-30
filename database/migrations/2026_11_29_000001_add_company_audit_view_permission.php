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

        $permissionId = Permission::query()->where('key', 'audit.view')->value('id');
        $hrManagerCode = config('company_hr_manager_role.code');
        if ($permissionId !== null && is_string($hrManagerCode)) {
            DB::table('roles')->where('code', $hrManagerCode)->orderBy('id')->get(['id'])->each(function ($role) use ($permissionId): void {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $role->id,
                    'permission_id' => $permissionId,
                ]);
            });
        }
    }

    public function down(): void
    {
        // Keep permissions and role assignments to avoid removing grants in active use.
    }
};
