<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Identity\Models\Role;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Support\Facades\DB;

$role = Role::where('company_id', 5)->where('code', 'hr_employee')->firstOrFail();
$companyScope = DataScopeType::where('key', 'company')->firstOrFail();
$count = 0;

foreach ($role->permissions()->get() as $permission) {
    $rolePermissionId = DB::table('role_permissions')
        ->where('role_id', $role->id)
        ->where('permission_id', $permission->id)
        ->value('id');

    if (! $rolePermissionId) continue;

    DB::table('role_permission_scopes')->updateOrInsert([
        'role_permission_id' => $rolePermissionId,
        'data_scope_type_id' => $companyScope->id,
        'scope_target_id' => null,
    ], [
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $count++;
}

echo json_encode(['role_id' => $role->id, 'scope' => 'company', 'grants_scoped' => $count], JSON_UNESCAPED_SLASHES);
