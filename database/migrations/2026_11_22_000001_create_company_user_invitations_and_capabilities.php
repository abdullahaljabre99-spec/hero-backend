<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['identity.users.view', 'View Company User Accounts'],
        ['identity.users.invite', 'Invite Company Users to Activate Their Accounts'],
        ['identity.managers.assign', 'Assign Direct or Department Manager Profiles'],
    ];

    public function up(): void
    {
        Schema::create('company_user_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'accepted_at', 'revoked_at']);
            $table->index('expires_at');
        });

        $now = now();
        foreach (self::PERMISSIONS as [$key, $label]) {
            DB::table('permissions')->insertOrIgnore([
                'key' => $key,
                'label' => $label,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleIds = DB::table('roles')
            ->whereNotNull('company_id')
            ->whereIn('code', ['company-admin', 'hr_employee'])
            ->pluck('id');
        $permissionIds = DB::table('permissions')
            ->whereIn('key', array_column(self::PERMISSIONS, 0))
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('key', array_column(self::PERMISSIONS, 0))
            ->pluck('id');

        DB::table('role_permission_scopes')->whereIn('role_permission_id', function ($query) use ($permissionIds): void {
            $query->select('id')->from('role_permissions')->whereIn('permission_id', $permissionIds);
        })->delete();
        DB::table('role_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        Schema::dropIfExists('company_user_invitations');
    }
};
