<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;

$role = Role::where('company_id', 5)->where('code', 'hr_employee')->firstOrFail();

$phaseOneAndTwoKeys = [
    'dashboard.view',
    'organization.view', 'organization.create', 'organization.update', 'organization.delete',
    'employees.view', 'employees.create', 'employees.update', 'employees.transfer', 'employees.organization_history.view',
    'identity.roles.view', 'identity.permissions.view',

    'attendance.view', 'attendance.movements.create', 'attendance.results.calculate',
    'attendance.exceptions.resolve', 'attendance.corrections.manage', 'attendance.corrections.approve', 'attendance.corrections.apply',
    'shifts.view', 'shifts.manage', 'shifts.assignments.manage',

    'holidays.view', 'holidays.manage',
    'leave.types.view', 'leave.types.manage',
    'leave.balances.view', 'leave.balances.adjust',
    'leave.requests.view', 'leave.requests.create', 'leave.requests.approve', 'leave.requests.reject',
    'leave.requests.return', 'leave.requests.cancel', 'leave.requests.resubmit',
    'leave.conflicts.view', 'leave.conflicts.resolve',

    'overtime.rules.view', 'overtime.rules.manage',
    'overtime.assignments.view', 'overtime.assignments.create', 'overtime.assignments.submit',
    'overtime.assignments.approve', 'overtime.assignments.reject', 'overtime.assignments.return', 'overtime.assignments.cancel',
    'overtime.results.view', 'overtime.results.calculate', 'overtime.results.approve_hours', 'overtime.results.reject_hours',
];

$ids = Permission::whereIn('key', $phaseOneAndTwoKeys)->pluck('id');
$role->permissions()->sync($ids);

echo json_encode([
    'role_id' => $role->id,
    'role_code' => $role->code,
    'permission_count' => $ids->count(),
    'excluded_platform_permissions' => true,
], JSON_UNESCAPED_SLASHES);
