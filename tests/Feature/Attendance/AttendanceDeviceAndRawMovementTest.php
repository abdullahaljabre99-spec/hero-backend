<?php

use App\Application\Actions\Attendance\RecordRawMovementAction;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\DataScopeType;
use App\Domain\Organization\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function grantAttendancePermissionWithScope(
    User $user,
    Company $company,
    string $permissionKey,
    string $scopeKey,
    ?int $targetId = null,
    string $roleName = 'Attendance scope test role',
): void {
    $permission = Permission::query()->firstOrCreate(
        ['key' => $permissionKey],
        ['label' => $permissionKey, 'status' => 'active'],
    );
    $role = Role::query()->create([
        'company_id' => $company->id,
        'name' => $roleName,
        'code' => 'AST-'.strtoupper(str()->random(8)),
        'status' => 'active',
    ]);
    $role->permissions()->attach($permission->id);
    $user->roles()->attach($role->id, ['company_id' => $company->id]);

    $rolePermissionId = DB::table('role_permissions')
        ->where('role_id', $role->id)
        ->where('permission_id', $permission->id)
        ->value('id');
    $scopeType = DataScopeType::query()->firstOrCreate(
        ['key' => $scopeKey],
        ['label' => $scopeKey, 'is_active' => true],
    );

    DB::table('role_permission_scopes')->insert([
        'role_permission_id' => $rolePermissionId,
        'data_scope_type_id' => $scopeType->id,
        'scope_target_id' => $targetId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function grantUnscopedAttendancePermission(User $user, Company $company, string $permissionKey): void
{
    $permission = Permission::query()->firstOrCreate(
        ['key' => $permissionKey],
        ['label' => $permissionKey, 'status' => 'active'],
    );
    $role = Role::query()->create([
        'company_id' => $company->id,
        'name' => 'Unscoped attendance test role',
        'code' => 'AUT-'.strtoupper(str()->random(8)),
        'status' => 'active',
    ]);
    $role->permissions()->attach($permission->id);
    $user->roles()->attach($role->id, ['company_id' => $company->id]);
}

test('an attendance device can be created and synced', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);

    $response = $this->postJson("/api/companies/{$company->id}/attendance-devices", [
        'name' => 'Main Door', 'code' => 'DEV-1',
    ]);
    $response->assertStatus(201);

    $deviceId = $response->json('data.id');

    $this->postJson("/api/companies/{$company->id}/attendance-devices/{$deviceId}/sync")
        ->assertStatus(202);
});

test('a manual raw movement can be recorded via the API', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();

    $response = $this->postJson("/api/companies/{$company->id}/attendance-raw-movements", [
        'employee_id' => $employee->id,
        'occurred_at' => now()->toDateTimeString(),
        'movement_type' => 'in',
    ]);

    $response->assertStatus(201);
    $this->assertDatabaseHas('attendance_raw_movements', [
        'employee_id' => $employee->id,
        'source' => 'manual',
    ]);
});

test('raw movement listing returns the linked employee name and personnel number', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create([
        'first_name' => 'سارة',
        'last_name' => 'أحمد',
        'employee_number' => 'EMP-007',
    ]);
    $movement = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'employee_number' => null,
    ]);

    $this->getJson("/api/companies/{$company->id}/attendance-raw-movements")
        ->assertOk()
        ->assertJsonPath('data.0.employee_id', $employee->id)
        ->assertJsonPath('data.0.employee_name', 'سارة أحمد')
        ->assertJsonPath('data.0.employee_number', 'EMP-007')
        ->assertJsonPath('data.0.id', $movement->id);
});

test('a branch-scoped manual movement without a device inherits the employee branch', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $branch = Branch::factory()->for($company)->create();
    grantAttendancePermissionWithScope($actor, $company, 'attendance.view', DataScopeType::BRANCH, $branch->id);
    grantAttendancePermissionWithScope($actor, $company, 'attendance.movements.create', DataScopeType::BRANCH, $branch->id);
    $employee = Employee::factory()->for($company)->create(['branch_id' => $branch->id]);

    $response = $this->postJson("/api/companies/{$company->id}/attendance-raw-movements", [
        'employee_id' => $employee->id,
        'occurred_at' => now()->toDateTimeString(),
        'movement_type' => 'in',
    ]);

    $response->assertCreated();
    $this->assertDatabaseHas('attendance_raw_movements', [
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'source' => 'manual',
    ]);
});

test('no update or destroy route exists for raw movements', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $movement = AttendanceRawMovement::factory()->create(['company_id' => $company->id]);

    $this->patchJson("/api/companies/{$company->id}/attendance-raw-movements/{$movement->id}", [])
        ->assertStatus(404);

    $this->deleteJson("/api/companies/{$company->id}/attendance-raw-movements/{$movement->id}")
        ->assertStatus(404);
});

test('RecordRawMovementAction is idempotent on device_id + external_event_id', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();
    $device = AttendanceDevice::factory()->for($company)->create();

    $action = new RecordRawMovementAction;

    $first = $action->execute($company, [
        'employee_id' => $employee->id,
        'device_id' => $device->id,
        'external_event_id' => 'evt-123',
        'occurred_at' => now(),
        'movement_type' => 'in',
        'source' => 'webhook:test',
    ]);

    $second = $action->execute($company, [
        'employee_id' => $employee->id,
        'device_id' => $device->id,
        'external_event_id' => 'evt-123',
        'occurred_at' => now(),
        'movement_type' => 'in',
        'source' => 'webhook:test',
    ]);

    expect($second->id)->toBe($first->id);
    expect(AttendanceRawMovement::where('external_event_id', 'evt-123')->count())->toBe(1);
});

test('a device from another company is not reachable', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompany($actor, $companyA);
    grantAttendanceAccess($actor, $companyA);
    $companyB = Company::factory()->create();
    $device = AttendanceDevice::factory()->for($companyB)->create();

    $this->getJson("/api/companies/{$companyA->id}/attendance-devices/{$device->id}")->assertStatus(404);
});

test('a company-scoped attendance permission sees every company branch but not another company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.devices.view',
        DataScopeType::COMPANY,
        roleName: 'HR Admin',
    );
    grantAttendancePermissionWithScope($actor, $company, 'attendance.view', DataScopeType::COMPANY);

    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);
    AttendanceDevice::factory()->for($company)->create(['branch_id' => null]);

    $this->getJson("/api/companies/{$company->id}/attendance-devices")
        ->assertOk()
        ->assertJsonCount(3, 'data');
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
    $this->getJson("/api/companies/{$company->id}/attendance-raw-movements")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $otherCompany = Company::factory()->create();
    AttendanceDevice::factory()->for($otherCompany)->create();
    $this->getJson("/api/companies/{$otherCompany->id}/attendance-devices")->assertNotFound();
});

test('multiple branch grants for the same permission are combined without broadening to the company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    grantAttendancePermissionWithScope($actor, $company, 'attendance.devices.view', DataScopeType::BRANCH, $branchA->id);
    grantAttendancePermissionWithScope($actor, $company, 'attendance.devices.view', DataScopeType::BRANCH, $branchB->id);

    $deviceA = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    $deviceB = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);
    AttendanceDevice::factory()->for($company)->create(['branch_id' => null]);

    $this->getJson("/api/companies/{$company->id}/attendance-devices")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['id' => $deviceA->id])
        ->assertJsonFragment(['id' => $deviceB->id]);
});

test('branch scope filters devices and blocks access, writes, moves, and unscoped records', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.devices.manage',
        DataScopeType::BRANCH,
        $branchA->id,
    );

    $deviceA = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    $deviceB = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);
    AttendanceDevice::factory()->for($company)->create(['branch_id' => null]);

    $this->getJson("/api/companies/{$company->id}/attendance-devices")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $deviceA->id);
    $this->getJson("/api/companies/{$company->id}/attendance-devices/{$deviceB->id}")->assertNotFound();
    $this->patchJson("/api/companies/{$company->id}/attendance-devices/{$deviceB->id}", ['name' => 'Outside'])
        ->assertForbidden();
    $this->deleteJson("/api/companies/{$company->id}/attendance-devices/{$deviceB->id}")->assertNotFound();
    $this->postJson("/api/companies/{$company->id}/attendance-devices/{$deviceB->id}/sync")->assertNotFound();
    $this->patchJson("/api/companies/{$company->id}/attendance-devices/{$deviceA->id}", [
        'branch_id' => $branchB->id,
    ])->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/attendance-devices", [
        'name' => 'Outside branch',
        'code' => 'OUTSIDE',
        'branch_id' => $branchB->id,
    ])->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/attendance-devices", [
        'name' => 'Unassigned',
        'code' => 'UNASSIGNED',
    ])->assertForbidden();

    expect($deviceA->fresh()->branch_id)->toBe($branchA->id);
});

test('all held device permission scopes are intersected and missing or invalid scopes fail closed', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.devices.manage',
        DataScopeType::BRANCH,
        $branchA->id,
    );
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.devices.view',
        DataScopeType::COMPANY,
    );
    $deviceA = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);
    AttendanceDevice::factory()->for($company)->create(['branch_id' => null]);

    $this->getJson("/api/companies/{$company->id}/attendance-devices")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $deviceA->id);

    $unscopedUser = actingUser();
    joinCompany($unscopedUser, $company);
    grantUnscopedAttendancePermission($unscopedUser, $company, 'attendance.devices.view');
    $this->getJson("/api/companies/{$company->id}/attendance-devices")->assertForbidden();

    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->for($foreignCompany)->create();
    $invalidUser = actingUser();
    joinCompany($invalidUser, $company);
    grantAttendancePermissionWithScope(
        $invalidUser,
        $company,
        'attendance.devices.view',
        DataScopeType::BRANCH,
        $foreignBranch->id,
    );
    $this->getJson("/api/companies/{$company->id}/attendance-devices")->assertForbidden();

    $unsupportedUser = actingUser();
    joinCompany($unsupportedUser, $company);
    grantAttendancePermissionWithScope(
        $unsupportedUser,
        $company,
        'attendance.devices.view',
        DataScopeType::TEAM,
    );
    $this->getJson("/api/companies/{$company->id}/attendance-devices")->assertForbidden();
});

test('ingest-token permission is independent and still requires the device branch scope', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.devices.ingest_token',
        DataScopeType::BRANCH,
        $branchA->id,
    );
    $deviceA = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    $deviceB = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);

    $unscopedUser = actingUser();
    joinCompany($unscopedUser, $company);
    grantUnscopedAttendancePermission($unscopedUser, $company, 'attendance.devices.ingest_token');
    $this->postJson("/api/companies/{$company->id}/attendance-devices/{$deviceA->id}/ingest-token")
        ->assertForbidden();

    Sanctum::actingAs($actor);
    $this->postJson("/api/companies/{$company->id}/attendance-devices/{$deviceA->id}/ingest-token")
        ->assertCreated()
        ->assertJsonStructure(['data' => ['device_id', 'token', 'note']]);
    $this->postJson("/api/companies/{$company->id}/attendance-devices/{$deviceB->id}/ingest-token")
        ->assertNotFound();
});

test('manager role names alone do not grant attendance-device access', function () {
    $company = Company::factory()->create();

    foreach (['Department Manager', 'Direct Manager'] as $name) {
        $actor = actingUser();
        joinCompany($actor, $company);
        $role = Role::query()->create([
            'company_id' => $company->id,
            'name' => $name,
            'code' => 'MGR-'.strtoupper(str()->random(8)),
            'status' => 'active',
        ]);
        $actor->roles()->attach($role->id, ['company_id' => $company->id]);

        $this->getJson("/api/companies/{$company->id}/attendance-devices")->assertForbidden();
    }
});

test('department and direct-manager grants stay within branches represented by their scope', function () {
    $company = Company::factory()->create();
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();

    $departmentUser = actingUser();
    joinCompany($departmentUser, $company);
    $department = Department::factory()->for($company)->create(['branch_id' => $branchA->id]);
    grantAttendancePermissionWithScope(
        $departmentUser,
        $company,
        'attendance.devices.view',
        DataScopeType::DEPARTMENT,
        $department->id,
    );
    AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);
    $this->getJson("/api/companies/{$company->id}/attendance-devices")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $manager = Employee::factory()->for($company)->create();
    $directReport = Employee::factory()->for($company)->create([
        'branch_id' => $branchA->id,
        'manager_id' => $manager->id,
    ]);
    $directManagerUser = actingUser();
    joinCompany($directManagerUser, $company);
    $directManagerUser->forceFill(['employee_id' => $manager->id])->save();
    grantAttendancePermissionWithScope(
        $directManagerUser,
        $company,
        'attendance.devices.view',
        DataScopeType::COMPANY,
    );
    grantAttendancePermissionWithScope(
        $directManagerUser,
        $company,
        Permission::DIRECT_REPORTS_SCOPE,
        DataScopeType::EMPLOYEES_UNDER_MANAGER,
        $manager->id,
    );
    AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);

    $this->getJson("/api/companies/{$company->id}/attendance-devices")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect($directReport->branch_id)->toBe($branchA->id);
});

test('printer and print-job endpoints cannot reveal linked devices or movements outside the branch scope', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.printers.view',
        DataScopeType::BRANCH,
        $branchA->id,
    );
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.print_jobs.view',
        DataScopeType::BRANCH,
        $branchA->id,
    );

    $deviceA = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    $deviceB = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);
    $printerA = AttendancePrinter::factory()->for($company)->create([
        'branch_id' => $branchA->id,
        'device_id' => $deviceA->id,
    ]);
    $printerB = AttendancePrinter::factory()->for($company)->create([
        'branch_id' => $branchB->id,
        'device_id' => $deviceB->id,
    ]);
    $movementA = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'device_id' => $deviceA->id,
        'branch_id' => $branchA->id,
    ]);
    $movementB = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'device_id' => $deviceB->id,
        'branch_id' => $branchB->id,
    ]);
    $jobA = AttendancePrintJob::factory()->create([
        'company_id' => $company->id,
        'raw_movement_id' => $movementA->id,
        'printer_id' => $printerA->id,
    ]);
    $jobB = AttendancePrintJob::factory()->create([
        'company_id' => $company->id,
        'raw_movement_id' => $movementB->id,
        'printer_id' => $printerB->id,
    ]);

    $this->getJson("/api/companies/{$company->id}/attendance-printers")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $printerA->id);
    $this->getJson("/api/companies/{$company->id}/attendance-printers/{$printerB->id}")->assertNotFound();
    $this->getJson("/api/companies/{$company->id}/attendance-print-jobs")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $jobA->id);
    $this->getJson("/api/companies/{$company->id}/attendance-print-jobs/{$jobB->id}")->assertNotFound();
    $this->getJson("/api/companies/{$company->id}/attendance-print-jobs?raw_movement_id={$movementB->id}")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('raw movements are constrained by their branch and manual creation cannot cross it', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    grantAttendancePermissionWithScope($actor, $company, 'attendance.view', DataScopeType::BRANCH, $branchA->id);
    grantAttendancePermissionWithScope(
        $actor,
        $company,
        'attendance.movements.create',
        DataScopeType::BRANCH,
        $branchA->id,
    );
    $deviceA = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchA->id]);
    $deviceB = AttendanceDevice::factory()->for($company)->create(['branch_id' => $branchB->id]);
    $employeeA = Employee::factory()->for($company)->create(['branch_id' => $branchA->id]);
    $employeeB = Employee::factory()->for($company)->create(['branch_id' => $branchB->id]);
    AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'device_id' => $deviceA->id,
        'branch_id' => $branchA->id,
    ]);
    AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'device_id' => $deviceB->id,
        'branch_id' => $branchB->id,
    ]);
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'branch_id' => null]);

    $this->getJson("/api/companies/{$company->id}/attendance-raw-movements")
        ->assertOk()
        ->assertJsonCount(1, 'data');
    $this->postJson("/api/companies/{$company->id}/attendance-raw-movements", [
        'employee_id' => $employeeA->id,
        'device_id' => $deviceA->id,
        'occurred_at' => now()->toDateTimeString(),
        'movement_type' => 'in',
    ])->assertCreated()->assertJsonPath('data.branch_id', $branchA->id);
    $this->postJson("/api/companies/{$company->id}/attendance-raw-movements", [
        'employee_id' => $employeeB->id,
        'device_id' => $deviceA->id,
        'occurred_at' => now()->toDateTimeString(),
        'movement_type' => 'in',
    ])->assertForbidden();
});
