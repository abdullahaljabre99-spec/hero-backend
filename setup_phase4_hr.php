<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Support\Facades\DB;

$role = Role::where('company_id', 5)->where('code', 'hr_employee')->firstOrFail();

$keys = [
    'dashboard.view',
    'organization.view', 'organization.create', 'organization.update', 'organization.delete',
    'employees.view', 'employees.create', 'employees.update', 'employees.transfer', 'employees.organization_history.view', 'employees.lifecycle.manage',
    'identity.roles.view', 'identity.permissions.view',

    'attendance.view', 'attendance.movements.create', 'attendance.results.calculate', 'attendance.exceptions.resolve',
    'attendance.corrections.manage', 'attendance.corrections.approve', 'attendance.corrections.apply',
    'shifts.view', 'shifts.manage', 'shifts.assignments.manage',
    'holidays.view', 'holidays.manage',
    'leave.types.view', 'leave.types.manage', 'leave.balances.view', 'leave.balances.adjust',
    'leave.requests.view', 'leave.requests.create', 'leave.requests.approve', 'leave.requests.reject', 'leave.requests.return', 'leave.requests.cancel', 'leave.requests.resubmit',
    'leave.conflicts.view', 'leave.conflicts.resolve',
    'overtime.rules.view', 'overtime.rules.manage', 'overtime.assignments.view', 'overtime.assignments.create', 'overtime.assignments.submit',
    'overtime.assignments.approve', 'overtime.assignments.reject', 'overtime.assignments.return', 'overtime.assignments.cancel',
    'overtime.results.view', 'overtime.results.calculate', 'overtime.results.approve_hours', 'overtime.results.reject_hours',

    'contracts.view', 'contracts.manage', 'document_types.manage', 'employee_documents.view', 'employee_documents.manage',
    'lifecycle_settings.view', 'lifecycle_settings.manage',
    'probation.view', 'probation.manage', 'probation.decide',
    'performance.view', 'performance.manage', 'performance.review_hr',
    'salary_changes.view', 'salary_changes.manage',
    'promotions.view', 'promotions.manage',
    'transfers.view', 'transfers.manage',
    'terminations.view', 'terminations.manage', 'terminations.determine', 'terminations.manual_amounts', 'terminations.clearance', 'terminations.review',
    'termination_settings.view', 'termination_settings.manage',

    'payroll.view', 'payroll.components.manage', 'payroll.periods.manage', 'payroll.manual_adjustments.manage',
    'payroll.retroactive_adjustments.manage', 'payroll.exchange_rates.manage',

    'reports.view', 'reports.export', 'search.use',
    'hr_services.catalog.manage', 'hr_services.requests.view', 'hr_services.requests.review',
    'hr_services.requests.decide', 'hr_services.requests.complete',
    'self_service.notifications.view',
];

$ids = Permission::whereIn('key', $keys)->pluck('id');
$role->permissions()->sync($ids);

$companyScope = DataScopeType::where('key', 'company')->firstOrFail();
foreach ($role->permissions()->get() as $permission) {
    $rolePermissionId = DB::table('role_permissions')->where('role_id', $role->id)->where('permission_id', $permission->id)->value('id');
    if ($rolePermissionId) {
        DB::table('role_permission_scopes')->updateOrInsert([
            'role_permission_id' => $rolePermissionId,
            'data_scope_type_id' => $companyScope->id,
            'scope_target_id' => null,
        ], ['created_at' => now(), 'updated_at' => now()]);
    }
}

echo json_encode([
    'role_id' => $role->id,
    'role_code' => $role->code,
    'permission_count' => $ids->count(),
    'scope' => 'company',
    'excluded_permissions' => ['platform.*', 'announcements.manage', 'payroll.periods.approve', 'payroll.periods.close', 'terminations.approve', 'terminations.payment'],
], JSON_UNESCAPED_SLASHES);
