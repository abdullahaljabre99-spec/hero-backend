<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\Hash;

$company = Company::findOrFail(5);
$role = Role::where('company_id', $company->id)->where('code', 'hr_employee')->firstOrFail();

$keys = [
    'dashboard.view',
    'organization.view',
    'organization.create',
    'organization.update',
    'organization.delete',
    'employees.view',
    'employees.create',
    'employees.update',
    'employees.transfer',
    'employees.organization_history.view',
    'identity.roles.view',
    'identity.permissions.view',
];

$ids = Permission::whereIn('key', $keys)->pluck('id');
$role->permissions()->sync($ids);

$user = User::where('email', 'hr.specialist@alaa.com')->first();
if (! $user) {
    $user = User::create([
        'name' => 'HR Specialist',
        'email' => 'hr.specialist@alaa.com',
        'password' => Hash::make('HRQA@123456789'),
        'company_id' => $company->id,
        'status' => 'active',
    ]);
} else {
    $user->fill([
        'name' => 'HR Specialist',
        'company_id' => $company->id,
        'status' => 'active',
    ])->save();
}

$user->roles()->syncWithoutDetaching([$role->id => ['company_id' => $company->id]]);

echo json_encode([
    'company_id' => $company->id,
    'role_id' => $role->id,
    'permission_count' => $ids->count(),
    'user_id' => $user->id,
    'email' => $user->email,
], JSON_UNESCAPED_SLASHES);
