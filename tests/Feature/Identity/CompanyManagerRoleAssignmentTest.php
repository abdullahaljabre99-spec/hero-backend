<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\RolePermissionScope;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\UserInvitation;
use App\Domain\Organization\Models\DataScopeType;
use App\Domain\Organization\Models\Department;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function managerAssignmentActor(Company $company): User
{
    test()->seed(DatabaseSeeder::class);

    $actor = actingUser();
    joinCompany($actor, $company);
    grantPermission($actor, 'identity.managers.assign', $company->id);

    return $actor;
}

it('returns manager profiles from the backend permission catalogue', function () {
    $company = Company::factory()->create();
    managerAssignmentActor($company);

    $profiles = config('company_manager_roles');
    $response = $this->getJson("/api/companies/{$company->id}/manager-profiles")
        ->assertOk();
    $actualProfiles = collect($response->json('data'))->keyBy('manager_type');

    foreach ($profiles as $managerType => $profile) {
        $catalogue = Permission::query()
            ->whereIn('key', $profile['permissions'])
            ->where('status', 'active')
            ->get(['key', 'label'])
            ->keyBy('key');

        expect($catalogue)->toHaveCount(count($profile['permissions']))
            ->and($actualProfiles->get($managerType))->toMatchArray([
                'manager_type' => $managerType,
                'name' => $profile['name'],
                'scope_type' => $profile['scope_type'],
                'permissions' => array_map(
                    fn (string $key): array => ['key' => $key, 'label' => $catalogue->get($key)->label],
                    $profile['permissions'],
                ),
            ]);
    }
});

it('assigns a direct manager profile with only direct-report scopes', function () {
    $company = Company::factory()->create();
    managerAssignmentActor($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $report = Employee::factory()->create([
        'company_id' => $company->id,
        'manager_id' => $employee->id,
    ]);
    $otherEmployee = Employee::factory()->create(['company_id' => $company->id]);
    $target = User::factory()->create([
        'company_id' => $company->id,
        'status' => 'inactive',
    ]);
    UserInvitation::query()->create([
        'user_id' => $target->id,
        'token_hash' => hash('sha256', str_repeat('c', 64)),
        'expires_at' => now()->addHour(),
    ]);

    $this->putJson("/api/companies/{$company->id}/users/{$target->id}/manager-assignment", [
        'employee_id' => $employee->id,
        'manager_type' => 'direct_manager',
    ])->assertOk()
        ->assertJsonPath('data.manager_type', 'direct_manager')
        ->assertJsonPath('data.employee_id', $employee->id)
        ->assertJsonPath('data.scope_type', DataScopeType::EMPLOYEES_UNDER_MANAGER)
        ->assertJsonPath('data.scope_target_id', null);

    $target->refresh();
    $role = Role::query()->findOrFail($target->roles()->wherePivot('company_id', $company->id)->value('roles.id'));
    expect($role->code)->toBe('system-direct-manager')
        ->and($target->employee_id)->toBe($employee->id)
        ->and($role->permissions()->where('key', 'payroll.view')->exists())->toBeFalse()
        ->and($role->permissions()->where('key', 'self_service.team.view')->exists())->toBeTrue();

    $scopePermissionIds = $role->permissions()
        ->whereIn('permissions.key', config('company_manager_roles.direct_manager.scoped_permissions'))
        ->pluck('permissions.id');
    expect(RolePermissionScope::query()
        ->whereIn('role_permission_id', function ($query) use ($role, $scopePermissionIds): void {
            $query->select('id')->from('role_permissions')
                ->where('role_id', $role->id)
                ->whereIn('permission_id', $scopePermissionIds);
        })
        ->where('scope_target_id', null)
        ->count())->toBe(count(config('company_manager_roles.direct_manager.scoped_permissions')));

    $target->forceFill(['status' => 'active'])->save();
    Sanctum::actingAs($target, ['*']);
    $this->getJson('/api/self-service/team/employees')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $report->id)
        ->assertJsonMissing(['id' => $otherEmployee->id]);
});

it('creates department-specific manager roles scoped to their own department', function () {
    $company = Company::factory()->create();
    managerAssignmentActor($company);
    $departmentA = Department::factory()->create(['company_id' => $company->id]);
    $departmentB = Department::factory()->create(['company_id' => $company->id]);
    $employeeA = Employee::factory()->create(['company_id' => $company->id, 'department_id' => $departmentA->id]);
    $employeeB = Employee::factory()->create(['company_id' => $company->id, 'department_id' => $departmentB->id]);
    $coworkerA = Employee::factory()->create(['company_id' => $company->id, 'department_id' => $departmentA->id]);
    $userA = User::factory()->create(['company_id' => $company->id]);
    $userB = User::factory()->create(['company_id' => $company->id]);

    $this->putJson("/api/companies/{$company->id}/users/{$userA->id}/manager-assignment", [
        'employee_id' => $employeeA->id,
        'manager_type' => 'department_manager',
    ])->assertOk()
        ->assertJsonPath('data.scope_type', DataScopeType::DEPARTMENT)
        ->assertJsonPath('data.scope_target_id', $departmentA->id);

    $this->putJson("/api/companies/{$company->id}/users/{$userB->id}/manager-assignment", [
        'employee_id' => $employeeB->id,
        'manager_type' => 'department_manager',
    ])->assertOk()
        ->assertJsonPath('data.scope_target_id', $departmentB->id);

    $roleA = Role::query()->where('code', 'system-department-manager-'.$departmentA->id)->firstOrFail();
    $roleB = Role::query()->where('code', 'system-department-manager-'.$departmentB->id)->firstOrFail();
    expect($roleA->id)->not->toBe($roleB->id)
        ->and($roleA->permissions()->where('key', 'employees.scope.direct_reports')->exists())->toBeFalse()
        ->and($roleA->permissions()->where('key', 'payroll.view')->exists())->toBeFalse();

    $employeesViewPermissionId = Permission::query()->where('key', 'employees.view')->value('id');
    $scopeA = RolePermissionScope::query()
        ->whereHas('rolePermission', fn ($query) => $query
            ->where('role_id', $roleA->id)
            ->where('permission_id', $employeesViewPermissionId))
        ->firstOrFail();
    $scopeB = RolePermissionScope::query()
        ->whereHas('rolePermission', fn ($query) => $query
            ->where('role_id', $roleB->id)
            ->where('permission_id', $employeesViewPermissionId))
        ->firstOrFail();

    expect($scopeA->scope_target_id)->toBe($departmentA->id)
        ->and($scopeB->scope_target_id)->toBe($departmentB->id);

    Sanctum::actingAs($userA, ['*']);
    $this->getJson("/api/companies/{$company->id}/employees")
        ->assertOk()
        ->assertJsonFragment(['id' => $employeeA->id])
        ->assertJsonFragment(['id' => $coworkerA->id])
        ->assertJsonMissing(['id' => $employeeB->id]);
});

it('rejects manager assignment without the scoped manager permission', function () {
    $company = Company::factory()->create();
    $actor = actingUser();
    joinCompany($actor, $company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $target = User::factory()->create(['company_id' => $company->id]);

    $this->putJson("/api/companies/{$company->id}/users/{$target->id}/manager-assignment", [
        'employee_id' => $employee->id,
        'manager_type' => 'direct_manager',
    ])->assertForbidden();
    $this->getJson("/api/companies/{$company->id}/manager-profiles")->assertForbidden();

    expect($target->roles()->wherePivot('company_id', $company->id)->exists())->toBeFalse();
});

it('allows editing and syncing system-managed manager role profiles but prevents deleting them', function () {
    test()->seed(DatabaseSeeder::class);
    $company = Company::factory()->create();
    $admin = actingUser();
    joinCompany($admin, $company);
    grantPermission($admin, 'identity.roles.manage', $company->id);
    $role = Role::factory()->create([
        'company_id' => $company->id,
        'code' => 'system-direct-manager',
    ]);

    $this->patchJson("/api/companies/{$company->id}/roles/{$role->id}", [
        'name' => 'Escalated Manager',
    ])->assertOk();

    $permission = Permission::query()->firstOrCreate(
        ['key' => 'organization.view'],
        ['label' => 'View Organization', 'status' => 'active'],
    );
    $this->patchJson("/api/companies/{$company->id}/roles/{$role->id}/permissions", [
        'permission_ids' => [$permission->id],
    ])->assertOk();
    expect($role->fresh()->permissions()->pluck('permissions.key')->all())->toBe(['organization.view']);

    $this->deleteJson("/api/companies/{$company->id}/roles/{$role->id}")->assertForbidden();
});
