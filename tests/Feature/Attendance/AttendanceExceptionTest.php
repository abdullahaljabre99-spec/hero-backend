<?php

use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('an open exception can be explicitly resolved with a required note', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $exception = AttendanceException::factory()->create(['company_id' => $company->id]);

    $response = $this->postJson("/api/companies/{$company->id}/attendance-exceptions/{$exception->id}/resolve", [
        'resolution_note' => 'Confirmed with employee, approved manual out punch.',
    ]);

    $response->assertStatus(200)->assertJsonPath('data.status', 'resolved');
    $this->assertDatabaseHas('attendance_exceptions', ['id' => $exception->id, 'status' => 'resolved']);
});

test('resolving without a resolution note is rejected', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $exception = AttendanceException::factory()->create(['company_id' => $company->id]);

    $this->postJson("/api/companies/{$company->id}/attendance-exceptions/{$exception->id}/resolve", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['resolution_note']);
});

test('exceptions can be filtered by status', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    AttendanceException::factory()->create(['company_id' => $company->id, 'status' => AttendanceException::STATUS_OPEN]);
    AttendanceException::factory()->create(['company_id' => $company->id, 'status' => AttendanceException::STATUS_RESOLVED]);

    $response = $this->getJson("/api/companies/{$company->id}/attendance-exceptions?status=open");

    $response->assertStatus(200)->assertJsonCount(1, 'data');
});

test('exception listing and resolution enforce their employee scopes and include employee branch details', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $allowedBranch = Branch::factory()->for($company)->create(['name' => 'Allowed branch']);
    $otherBranch = Branch::factory()->for($company)->create(['name' => 'Other branch']);

    $grantBranchPermission = function (string $permissionKey) use ($actor, $company, $allowedBranch): void {
        $permission = Permission::query()->firstOrCreate(
            ['key' => $permissionKey],
            ['label' => $permissionKey, 'status' => 'active'],
        );
        $role = Role::query()->create([
            'company_id' => $company->id,
            'name' => 'Exception branch scope '.$permissionKey,
            'code' => 'EXC-'.strtoupper(str()->random(8)),
            'status' => 'active',
        ]);
        $role->permissions()->attach($permission->id);
        $actor->roles()->attach($role->id, ['company_id' => $company->id]);
        $rolePermissionId = DB::table('role_permissions')
            ->where('role_id', $role->id)
            ->where('permission_id', $permission->id)
            ->value('id');
        $scopeType = DataScopeType::query()->firstOrCreate(
            ['key' => DataScopeType::BRANCH],
            ['label' => 'Branch', 'is_active' => true],
        );
        DB::table('role_permission_scopes')->insert([
            'role_permission_id' => $rolePermissionId,
            'data_scope_type_id' => $scopeType->id,
            'scope_target_id' => $allowedBranch->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };
    $grantBranchPermission('attendance.view');
    $grantBranchPermission('attendance.exceptions.resolve');

    $allowedEmployee = Employee::factory()->for($company)->create([
        'branch_id' => $allowedBranch->id,
        'first_name' => 'Lina',
        'last_name' => 'Allowed',
    ]);
    $otherEmployee = Employee::factory()->for($company)->create(['branch_id' => $otherBranch->id]);
    $allowedException = AttendanceException::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $allowedEmployee->id,
    ]);
    $otherException = AttendanceException::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $otherEmployee->id,
    ]);

    $this->getJson("/api/companies/{$company->id}/attendance-exceptions")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $allowedException->id)
        ->assertJsonPath('data.0.employee.first_name', 'Lina')
        ->assertJsonPath('data.0.employee.branch.name', 'Allowed branch');

    $this->postJson("/api/companies/{$company->id}/attendance-exceptions/{$otherException->id}/resolve", [
        'resolution_note' => 'Outside the resolution scope.',
    ])->assertForbidden();

    $this->postJson("/api/companies/{$company->id}/attendance-exceptions/{$allowedException->id}/resolve", [
        'resolution_note' => 'Resolved within the branch scope.',
    ])->assertOk()->assertJsonPath('data.status', 'resolved');
});

test('exception access fails closed when permission scope metadata is missing', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);

    foreach (['attendance.view', 'attendance.exceptions.resolve'] as $permissionKey) {
        $permission = Permission::query()->firstOrCreate(
            ['key' => $permissionKey],
            ['label' => $permissionKey, 'status' => 'active'],
        );
        $role = Role::query()->create([
            'company_id' => $company->id,
            'name' => 'Unscoped exception '.$permissionKey,
            'code' => 'UNS-'.strtoupper(str()->random(8)),
            'status' => 'active',
        ]);
        $role->permissions()->attach($permission->id);
        $actor->roles()->attach($role->id, ['company_id' => $company->id]);
    }

    $exception = AttendanceException::factory()->create(['company_id' => $company->id]);

    $this->getJson("/api/companies/{$company->id}/attendance-exceptions")->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/attendance-exceptions/{$exception->id}/resolve", [
        'resolution_note' => 'No valid data scope.',
    ])->assertForbidden();

    $this->assertDatabaseHas('attendance_exceptions', [
        'id' => $exception->id,
        'status' => AttendanceException::STATUS_OPEN,
    ]);
});
