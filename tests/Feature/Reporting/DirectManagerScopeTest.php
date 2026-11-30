<?php

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\DataScopeType;
use App\Domain\Reporting\Reporting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/ReportingTestHelpers.php';

it('limits attendance corrections to current direct reports even within the same branch', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $branch = rpBranch($company);
    $direct = rpEmployee($company, [
        'manager_id' => $manager->id,
        'branch_id' => $branch->id,
    ]);
    $peer = rpEmployee($company, ['branch_id' => $branch->id]);
    $user = rpUser($company, [
        'attendance.view' => [[DataScopeType::COMPANY, null]],
        'attendance.corrections.manage' => [[DataScopeType::COMPANY, null]],
        'attendance.corrections.approve' => [[DataScopeType::COMPANY, null]],
        Permission::DIRECT_REPORTS_SCOPE => [[DataScopeType::EMPLOYEES_UNDER_MANAGER, $manager->id]],
    ], $manager);
    $directCorrection = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $direct->id,
    ]);
    $peerCorrection = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $peer->id,
    ]);

    $this->getJson(rpUrl($company, 'attendance-corrections'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $directCorrection->id);

    $this->postJson(rpUrl($company, "attendance-corrections/{$peerCorrection->id}/approve"), [])
        ->assertForbidden();

    $payload = [
        'date' => '2026-03-03',
        'correction_type' => AttendanceCorrectionRequest::TYPE_ADD_IN,
        'new_time' => '2026-03-03 09:00:00',
        'reason' => 'Forgot to record arrival.',
    ];
    $this->postJson(rpUrl($company, "employees/{$direct->id}/attendance-corrections"), $payload)
        ->assertCreated();
    $this->postJson(rpUrl($company, "employees/{$peer->id}/attendance-corrections"), $payload)
        ->assertForbidden();
});

it('limits raw attendance movements and manual entries to current direct reports', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $branch = rpBranch($company);
    $direct = rpEmployee($company, [
        'manager_id' => $manager->id,
        'branch_id' => $branch->id,
    ]);
    $peer = rpEmployee($company, ['branch_id' => $branch->id]);
    $user = rpUser($company, [
        'attendance.view' => [[DataScopeType::COMPANY, null]],
        'attendance.movements.create' => [[DataScopeType::COMPANY, null]],
        Permission::DIRECT_REPORTS_SCOPE => [[DataScopeType::EMPLOYEES_UNDER_MANAGER, $manager->id]],
    ], $manager);
    $directMovement = AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $direct->id,
        'branch_id' => $branch->id,
    ]);
    AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $peer->id,
        'branch_id' => $branch->id,
    ]);

    $this->getJson(rpUrl($company, 'attendance-raw-movements'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $directMovement->id);

    $payload = [
        'occurred_at' => '2026-03-03 09:00:00',
        'movement_type' => 'in',
    ];
    $this->postJson(rpUrl($company, 'attendance-raw-movements'), $payload + [
        'employee_id' => $direct->id,
    ])->assertCreated();
    $this->postJson(rpUrl($company, 'attendance-raw-movements'), $payload + [
        'employee_id' => $peer->id,
    ])->assertForbidden();
});

function dmGrantAdditionalScope(User $user, Company $company, string $permissionKey, string $scopeKey, ?int $target): void
{
    $permission = Permission::query()->firstOrCreate(
        ['key' => $permissionKey],
        ['label' => $permissionKey, 'status' => 'active'],
    );
    $role = Role::factory()->create(['company_id' => $company->id, 'status' => 'active']);
    $role->permissions()->attach($permission->id);
    $user->roles()->attach($role->id, ['company_id' => $company->id]);

    $rolePermissionId = DB::table('role_permissions')
        ->where('role_id', $role->id)
        ->where('permission_id', $permission->id)
        ->value('id');
    $scopeType = DataScopeType::query()->firstOrCreate(
        ['key' => $scopeKey],
        ['label' => $scopeKey],
    );

    DB::table('role_permission_scopes')->insert([
        'role_permission_id' => $rolePermissionId,
        'data_scope_type_id' => $scopeType->id,
        'scope_target_id' => $target,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function dmVisibleEmployeeIds(ReportAccess $access, User $user, Company $company): array
{
    return $access->scopeFor($user, $company->id, 'employees.view')
        ->constrain(DB::table('employees')->where('company_id', $company->id))
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();
}

it('restricts manager scope to current direct reports and follows manager changes', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $newManager = rpEmployee($company);
    $direct = rpEmployee($company, ['manager_id' => $manager->id]);
    $indirect = rpEmployee($company, ['manager_id' => $direct->id]);
    $peer = rpEmployee($company);
    $former = rpEmployee($company, [
        'manager_id' => $manager->id,
        'status' => 'terminated',
        'termination_date' => '2025-12-01',
    ]);
    $inactive = rpEmployee($company, ['manager_id' => $manager->id, 'status' => 'inactive']);

    $oldManagerUser = rpUser($company, [
        'employees.view' => [['employees_under_manager', $manager->id]],
    ], $manager);
    $newManagerUser = rpUser($company, [
        'employees.view' => [['employees_under_manager', $newManager->id]],
    ], $newManager);
    $access = app(ReportAccess::class);

    expect(dmVisibleEmployeeIds($access, $oldManagerUser, $company))->toBe([$direct->id]);
    $direct->forceFill(['manager_id' => $newManager->id])->save();

    expect(dmVisibleEmployeeIds($access, $oldManagerUser, $company))->toBe([])
        ->and(dmVisibleEmployeeIds($access, $newManagerUser, $company))->toBe([$direct->id])
        ->and(dmVisibleEmployeeIds($access, $newManagerUser, $company))->not->toContain($indirect->id)
        ->and(dmVisibleEmployeeIds($access, $newManagerUser, $company))->not->toContain($peer->id)
        ->and(dmVisibleEmployeeIds($access, $newManagerUser, $company))->not->toContain($former->id)
        ->and(dmVisibleEmployeeIds($access, $newManagerUser, $company))->not->toContain($inactive->id);
});

it('intersects direct-manager scope with additional branch and department scopes', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $branch = rpBranch($company);
    $department = Department::factory()->create(['company_id' => $company->id]);
    $inBranch = rpEmployee($company, [
        'manager_id' => $manager->id,
        'branch_id' => $branch->id,
    ]);
    $inDepartment = rpEmployee($company, [
        'manager_id' => $manager->id,
        'department_id' => $department->id,
    ]);
    $outsideBoth = rpEmployee($company, ['manager_id' => $manager->id]);
    $peerInBranch = rpEmployee($company, ['branch_id' => $branch->id]);
    $peerInDepartment = rpEmployee($company, ['department_id' => $department->id]);

    $user = rpUser($company, [
        'employees.view' => [['employees_under_manager', $manager->id]],
    ], $manager);
    dmGrantAdditionalScope($user, $company, 'employees.view', 'branch', $branch->id);
    dmGrantAdditionalScope($user, $company, 'employees.view', 'department', $department->id);

    expect(dmVisibleEmployeeIds(app(ReportAccess::class), $user, $company))
        ->toBe([$inBranch->id, $inDepartment->id])
        ->not->toContain($outsideBoth->id)
        ->not->toContain($peerInBranch->id)
        ->not->toContain($peerInDepartment->id);
});

it('does not let a company scope on another required permission widen direct-manager access', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $direct = rpEmployee($company, ['manager_id' => $manager->id]);
    $peer = rpEmployee($company);
    $user = rpUser($company, [
        'employees.view' => [['employees_under_manager', $manager->id]],
        'reports.view' => [['company', null]],
    ], $manager);
    $scope = app(ReportAccess::class)->requireScopeForPermissions(
        $user,
        $company->id,
        ['reports.view', 'employees.view'],
    );

    $visibleIds = $scope->constrain(DB::table('employees')->where('company_id', $company->id))
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();

    expect($visibleIds)->toBe([$direct->id])->not->toContain($peer->id);
});

it('keeps a direct-manager restriction when an explicit company grant is also present', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $direct = rpEmployee($company, ['manager_id' => $manager->id]);
    $peer = rpEmployee($company);
    $user = rpUser($company, [
        'employees.view' => [['employees_under_manager', $manager->id]],
    ], $manager);
    dmGrantAdditionalScope($user, $company, 'employees.view', 'company', null);

    $scope = app(ReportAccess::class)->scopeFor($user, $company->id, 'employees.view');
    $visibleIds = $scope->constrain(DB::table('employees')->where('company_id', $company->id))
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();

    expect($scope->companyWide)->toBeFalse()
        ->and($scope->managerEmployeeId())->toBe($manager->id)
        ->and($visibleIds)->toBe([$direct->id])
        ->and($visibleIds)->not->toContain($peer->id);
});

it('fails closed without a valid manager grant and keeps an empty valid team empty', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $userWithoutScope = rpUser($company, ['employees.view' => []], $manager);

    expect(app(ReportAccess::class)->hasScope($userWithoutScope, $company->id, 'employees.view'))->toBeFalse()
        ->and(dmVisibleEmployeeIds(app(ReportAccess::class), $userWithoutScope, $company))->toBe([]);

    $userWithEmptyTeam = rpUser($company, [
        'employees.view' => [['employees_under_manager', $manager->id]],
    ], $manager);
    $scope = app(ReportAccess::class)->scopeFor($userWithEmptyTeam, $company->id, 'employees.view');

    expect($scope->isEmpty())->toBeFalse()
        ->and(dmVisibleEmployeeIds(app(ReportAccess::class), $userWithEmptyTeam, $company))->toBe([]);
});

it('does not allow a direct-manager scope to substitute for a destination scope', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    rpUser($company, [
        'employees.create' => [['employees_under_manager', $manager->id]],
    ], $manager);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-CREATE-001',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $manager->id,
    ])->assertForbidden();

    $this->assertDatabaseMissing('employees', [
        'company_id' => $company->id,
        'employee_number' => 'DM-CREATE-001',
    ]);
});

it('rejects a direct manager assigning a new employee to another manager or no manager', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $otherManager = rpEmployee($company);
    $branch = rpBranch($company);
    $user = rpUser($company, [
        'employees.create' => [['employees_under_manager', $manager->id]],
    ], $manager);
    dmGrantAdditionalScope($user, $company, 'employees.create', 'branch', $branch->id);

    $payload = [
        'employee_number' => 'DM-CREATE-002',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'branch_id' => $branch->id,
    ];

    $this->postJson(rpUrl($company, 'employees'), $payload + [
        'manager_id' => $otherManager->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['manager_id']);

    $this->postJson(rpUrl($company, 'employees'), array_merge($payload, [
        'employee_number' => 'DM-CREATE-003',
        'manager_id' => null,
    ]))->assertStatus(422)->assertJsonValidationErrors(['manager_id']);

    $this->postJson(rpUrl($company, 'employees'), array_merge($payload, [
        'employee_number' => 'DM-CREATE-004',
    ]))->assertStatus(422)->assertJsonValidationErrors(['manager_id']);
});

it('keeps branch scopes as an additional restriction for direct-manager creation', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $otherManager = rpEmployee($company);
    $allowedBranch = rpBranch($company);
    $otherBranch = rpBranch($company);
    $user = rpUser($company, [
        'employees.create' => [['employees_under_manager', $manager->id]],
    ], $manager);
    dmGrantAdditionalScope($user, $company, 'employees.create', 'branch', $allowedBranch->id);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-BRANCH-001',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $otherManager->id,
        'branch_id' => $allowedBranch->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['manager_id']);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-BRANCH-002',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $manager->id,
        'branch_id' => $otherBranch->id,
    ])->assertStatus(403);
});

it('preserves the direct manager assignment restriction across intersected scope grants', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $otherManager = rpEmployee($company);
    $branch = rpBranch($company);
    rpUser($company, [
        Permission::DIRECT_REPORTS_SCOPE => [['employees_under_manager', $manager->id]],
        'employees.create' => [['branch', $branch->id]],
    ], $manager);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-INTERSECTION-001',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $otherManager->id,
        'branch_id' => $branch->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['manager_id']);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-INTERSECTION-002',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $manager->id,
        'branch_id' => $branch->id,
    ])->assertStatus(201);
});

it('keeps department scopes as an additional restriction for direct-manager creation', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $otherManager = rpEmployee($company);
    $allowedDepartment = Department::factory()->create(['company_id' => $company->id]);
    $otherDepartment = Department::factory()->create(['company_id' => $company->id]);
    $user = rpUser($company, [
        'employees.create' => [['employees_under_manager', $manager->id]],
    ], $manager);
    dmGrantAdditionalScope($user, $company, 'employees.create', 'department', $allowedDepartment->id);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-DEPT-001',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $otherManager->id,
        'department_id' => $allowedDepartment->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['manager_id']);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-DEPT-002',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $manager->id,
        'department_id' => $otherDepartment->id,
    ])->assertStatus(403);
});

it('restricts creation to the linked manager when an explicit company grant is also present', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $otherManager = rpEmployee($company);
    rpUser($company, [
        'employees.create' => [
            ['employees_under_manager', $manager->id],
            ['company', null],
        ],
    ], $manager);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-COMPANY-001',
        'first_name' => 'Company',
        'last_name' => 'Employee',
        'manager_id' => $otherManager->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['manager_id']);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-COMPANY-002',
        'first_name' => 'Direct',
        'last_name' => 'Report',
        'manager_id' => $manager->id,
    ])->assertStatus(201);

    $this->assertDatabaseHas('employees', [
        'company_id' => $company->id,
        'employee_number' => 'DM-COMPANY-002',
        'manager_id' => $manager->id,
    ]);
});

it('allows company-wide creation through an explicit valid company scope', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $chosenManager = rpEmployee($company);
    rpUser($company, ['employees.create'], $manager);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'HR-CREATE-001',
        'first_name' => 'Company',
        'last_name' => 'Employee',
        'manager_id' => $chosenManager->id,
    ])->assertStatus(201);

    $this->assertDatabaseHas('employees', [
        'company_id' => $company->id,
        'employee_number' => 'HR-CREATE-001',
        'manager_id' => $chosenManager->id,
    ]);
});

it('does not allow a company-scoped creator to choose a manager from another company', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $manager = rpEmployee($company);
    $foreignManager = rpEmployee($otherCompany);
    rpUser($company, ['employees.create'], $manager);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'HR-CREATE-002',
        'first_name' => 'Foreign',
        'last_name' => 'Manager',
        'manager_id' => $foreignManager->id,
    ])->assertStatus(422)->assertJsonValidationErrors(['manager_id']);
});

it('preserves department-manager creation without imposing a direct-manager assignment', function () {
    $company = Company::factory()->create();
    $department = Department::factory()->create(['company_id' => $company->id]);
    $departmentManager = rpEmployee($company);
    $chosenManager = rpEmployee($company);
    $user = rpUser($company, [
        'employees.create' => [['department', $department->id]],
    ], $departmentManager);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DEPT-CREATE-001',
        'first_name' => 'Department',
        'last_name' => 'Employee',
        'department_id' => $department->id,
        'manager_id' => $chosenManager->id,
    ])->assertStatus(201);

    $this->assertDatabaseHas('employees', [
        'company_id' => $company->id,
        'employee_number' => 'DEPT-CREATE-001',
        'manager_id' => $chosenManager->id,
    ]);
});

it('denies employee creation when the create scope is absent or invalid', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $otherManager = rpEmployee($company);
    $payload = [
        'employee_number' => 'DM-INVALID-001',
        'first_name' => 'Invalid',
        'last_name' => 'Scope',
        'manager_id' => $manager->id,
    ];

    rpUser($company, ['employees.create' => []], $manager);
    $this->postJson(rpUrl($company, 'employees'), $payload)->assertStatus(403);

    rpUser($company, [
        'employees.create' => [['employees_under_manager', $manager->id]],
    ]);
    $this->postJson(rpUrl($company, 'employees'), array_merge($payload, [
        'employee_number' => 'DM-INVALID-002',
    ]))->assertStatus(403);

    rpUser($company, [
        'employees.create' => [['employees_under_manager', $otherManager->id]],
    ], $manager);
    $this->postJson(rpUrl($company, 'employees'), array_merge($payload, [
        'employee_number' => 'DM-INVALID-003',
    ]))->assertStatus(403);
});

it('keeps direct-manager read scope limited after employee creation', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $peer = rpEmployee($company);
    $user = rpUser($company, [
        'employees.create' => [['employees_under_manager', $manager->id]],
        'employees.view' => [['employees_under_manager', $manager->id]],
    ], $manager);

    $this->postJson(rpUrl($company, 'employees'), [
        'employee_number' => 'DM-READ-001',
        'first_name' => 'Visible',
        'last_name' => 'Report',
        'manager_id' => $manager->id,
    ])->assertStatus(201);

    $visibleIds = dmVisibleEmployeeIds(app(ReportAccess::class), $user, $company);
    expect($visibleIds)->toHaveCount(1)
        ->and($visibleIds[0])->not->toBe($peer->id);
});

it('fails closed when the explicit direct-manager restriction grant has no scope record', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $direct = rpEmployee($company, ['manager_id' => $manager->id]);
    $user = rpUser($company, [
        Permission::DIRECT_REPORTS_SCOPE => [],
        'employees.view' => [['company', null]],
    ], $manager);
    $access = app(ReportAccess::class);

    expect($access->hasScope($user, $company->id, 'employees.view'))->toBeFalse()
        ->and(dmVisibleEmployeeIds($access, $user, $company))->toBe([])
        ->and($access->canSeeEmployee($user, $company->id, 'employees.view', $direct->id))->toBeFalse();

    $branch = rpBranch($company);
    $userWithInvalidScope = rpUser($company, [
        Permission::DIRECT_REPORTS_SCOPE => [['branch', $branch->id]],
        'employees.view' => [['company', null]],
    ], $manager);

    expect($access->hasScope($userWithInvalidScope, $company->id, 'employees.view'))->toBeFalse()
        ->and(dmVisibleEmployeeIds($access, $userWithInvalidScope, $company))->toBe([]);
});

it('intersects the direct-manager restriction with all employee and reporting surfaces', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $direct = rpEmployee($company, [
        'manager_id' => $manager->id,
        'employee_number' => 'DM-SCOPE-001',
        'first_name' => 'Unique',
        'last_name' => 'Direct',
    ]);
    $peer = rpEmployee($company, [
        'employee_number' => 'DM-SCOPE-002',
        'first_name' => 'Unique',
        'last_name' => 'Peer',
    ]);
    rpUser($company, [
        Permission::DIRECT_REPORTS_SCOPE => [['employees_under_manager', $manager->id]],
        'employees.view' => [['company', null]],
        'reports.view' => [['company', null]],
        'reports.export' => [['company', null]],
        'dashboard.view' => [['company', null]],
        'search.use' => [['company', null]],
    ], $manager);

    $this->getJson(rpUrl($company, 'employees'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $direct->id);

    $this->getJson(rpUrl($company, 'reports/employees?to=2026-03-31'))
        ->assertOk()
        ->assertJsonPath('meta.total_rows', 1)
        ->assertJsonPath('data.0.employee_id', $direct->id);

    $export = $this->get(rpUrl($company, 'reports/employees/export?to=2026-03-31'))->assertOk();
    expect($export->streamedContent())
        ->toContain('DM-SCOPE-001')
        ->not->toContain('DM-SCOPE-002');

    $search = $this->getJson(rpUrl($company, 'search?q=Unique&entities[]=employee'))->assertOk();
    expect(array_column($search->json('data.results.employee'), 'id'))->toBe([$direct->id])
        ->not->toContain($peer->id);

    $this->getJson(rpUrl($company, 'dashboard?from=2026-03-01&to=2026-03-31'))
        ->assertOk()
        ->assertJsonPath('data.indicators.total_employees', 1);
});

it('keeps department and company scopes while using explicit grants rather than role names', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $insideDepartment = Department::factory()->create(['company_id' => $company->id]);
    $outsideDepartment = Department::factory()->create(['company_id' => $company->id]);
    $inside = rpEmployee($company, ['department_id' => $insideDepartment->id]);
    $directOutside = rpEmployee($company, [
        'department_id' => $outsideDepartment->id,
        'manager_id' => $manager->id,
    ]);
    $peer = rpEmployee($company);

    $departmentUser = rpUser($company, [
        'employees.view' => [['department', $insideDepartment->id]],
    ], $manager);
    expect(dmVisibleEmployeeIds(app(ReportAccess::class), $departmentUser, $company))
        ->toBe([$inside->id]);

    $companyUser = rpUser($company, [
        'employees.view' => [['company', null]],
    ], $manager);
    expect(dmVisibleEmployeeIds(app(ReportAccess::class), $companyUser, $company))
        ->toBe([$manager->id, $inside->id, $directOutside->id, $peer->id]);
});

it('does not turn a platform identity permission into company HR access', function () {
    $company = Company::factory()->create();
    $user = rpUser($company, []);
    $permission = Permission::query()->firstOrCreate(
        ['key' => 'platform.identity.manage'],
        ['label' => 'Platform identity management', 'status' => 'active'],
    );
    $role = Role::factory()->create(['company_id' => null, 'status' => 'active']);
    $role->permissions()->attach($permission->id);
    $user->roles()->attach($role->id, ['company_id' => null]);

    expect($user->hasPermission('platform.identity.manage'))->toBeTrue()
        ->and($user->can('viewAnyReport', [Reporting::class, $company]))->toBeFalse();
    $this->getJson(rpUrl($company, 'employees'))->assertForbidden();
});

it('denies a former manager after the employee is moved to another manager', function () {
    $company = Company::factory()->create();
    $formerManager = rpEmployee($company);
    $currentManager = rpEmployee($company);
    $employee = rpEmployee($company, ['manager_id' => $formerManager->id]);
    $formerManagerUser = rpUser($company, [
        Permission::DIRECT_REPORTS_SCOPE => [['employees_under_manager', $formerManager->id]],
        'employees.view' => [['company', null]],
    ], $formerManager);

    $employee->forceFill(['manager_id' => $currentManager->id])->save();

    expect(app(ReportAccess::class)->canSeeEmployee(
        $formerManagerUser,
        $company->id,
        'employees.view',
        $employee->id,
    ))->toBeFalse();
    $this->getJson(rpUrl($company, "employees/{$employee->id}"))->assertNotFound();
});
