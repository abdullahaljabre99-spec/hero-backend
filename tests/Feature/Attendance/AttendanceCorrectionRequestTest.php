<?php

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('an employee correction request can be submitted', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();

    $response = $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/attendance-corrections", [
        'date' => '2026-01-05',
        'correction_type' => AttendanceCorrectionRequest::TYPE_ADD_OUT,
        'new_time' => '2026-01-05 17:00:00',
        'reason' => 'Forgot to punch out.',
    ]);

    $response->assertStatus(201)->assertJsonPath('data.status', 'submitted');
});

test('authorized HR can list correction requests through the company route', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();
    $correction = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
    ]);

    $this->getJson("/api/companies/{$company->id}/attendance-corrections")
        ->assertOk()
        ->assertJsonPath('data.0.id', $correction->id)
        ->assertJsonPath('data.0.employee_id', $employee->id);
});

test('correction list and review are limited to the permission branch scope', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    $allowedBranch = Branch::factory()->for($company)->create();
    $otherBranch = Branch::factory()->for($company)->create();

    $grantBranchPermission = function (string $permissionKey) use ($actor, $company, $allowedBranch): void {
        $permission = Permission::query()->firstOrCreate(
            ['key' => $permissionKey],
            ['label' => $permissionKey, 'status' => 'active'],
        );
        $role = Role::query()->create([
            'company_id' => $company->id,
            'name' => 'Correction branch scope '.$permissionKey,
            'code' => 'CORR-'.strtoupper(str()->random(8)),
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
    $grantBranchPermission('attendance.corrections.approve');

    $allowedEmployee = Employee::factory()->for($company)->create(['branch_id' => $allowedBranch->id]);
    $otherEmployee = Employee::factory()->for($company)->create(['branch_id' => $otherBranch->id]);
    $allowedCorrection = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $allowedEmployee->id,
    ]);
    $otherCorrection = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $otherEmployee->id,
    ]);

    $this->getJson("/api/companies/{$company->id}/attendance-corrections")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $allowedCorrection->id);
    $this->postJson("/api/companies/{$company->id}/attendance-corrections/{$otherCorrection->id}/approve", [])
        ->assertForbidden();
});

test('a correction cannot target another employee’s raw movement', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();
    $otherEmployee = Employee::factory()->for($company)->create();
    $movement = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $otherEmployee->id,
    ]);

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/attendance-corrections", [
        'date' => '2026-01-05',
        'correction_type' => AttendanceCorrectionRequest::TYPE_DELETE_DUPLICATE,
        'target_movement_id' => $movement->id,
        'reason' => 'Duplicate movement.',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['target_movement_id']);
});

test('rejecting a correction requires a reason', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $correction = AttendanceCorrectionRequest::factory()->create(['company_id' => $company->id]);

    $this->postJson("/api/companies/{$company->id}/attendance-corrections/{$correction->id}/reject", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);
});

test('approving then applying a correction creates a new raw movement without ever touching an existing one', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();
    $originalMovement = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'occurred_at' => '2026-01-05 09:00:00',
        'movement_type' => 'in',
    ]);

    $correction = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-01-05',
        'correction_type' => AttendanceCorrectionRequest::TYPE_ADD_OUT,
        'new_time' => '2026-01-05 17:00:00',
    ]);

    $this->postJson("/api/companies/{$company->id}/attendance-corrections/{$correction->id}/approve", [])
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'approved');

    $this->postJson("/api/companies/{$company->id}/attendance-corrections/{$correction->id}/apply")
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'applied');

    // The original "in" movement is completely unchanged.
    $this->assertDatabaseHas('attendance_raw_movements', [
        'id' => $originalMovement->id,
        'occurred_at' => '2026-01-05 09:00:00',
        'movement_type' => 'in',
    ]);

    // A NEW "out" movement was created, sourced from the correction.
    $this->assertDatabaseHas('attendance_raw_movements', [
        'employee_id' => $employee->id,
        'movement_type' => 'out',
        'source' => 'correction',
    ]);

    // The day was recalculated as a result.
    $this->assertDatabaseHas('attendance_daily_results', [
        'employee_id' => $employee->id,
        'date' => '2026-01-05',
    ]);
});

test('a correction cannot be applied before it is approved', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $correction = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'status' => AttendanceCorrectionRequest::STATUS_SUBMITTED,
    ]);

    $this->postJson("/api/companies/{$company->id}/attendance-corrections/{$correction->id}/apply")
        ->assertStatus(500);
});

test('delete_duplicate marks the target movement ignored rather than deleting it', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();
    $duplicateMovement = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'occurred_at' => '2026-01-05 09:02:00',
        'movement_type' => 'in',
    ]);

    $correction = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-01-05',
        'correction_type' => AttendanceCorrectionRequest::TYPE_DELETE_DUPLICATE,
        'target_movement_id' => $duplicateMovement->id,
    ]);

    $this->postJson("/api/companies/{$company->id}/attendance-corrections/{$correction->id}/approve", [])->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/attendance-corrections/{$correction->id}/apply")->assertStatus(200);

    $this->assertDatabaseHas('attendance_raw_movements', [
        'id' => $duplicateMovement->id,
        'status' => 'ignored',
    ]);
});
