<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\RolePermission;
use App\Domain\Identity\Models\RolePermissionScope;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('permissions can be synced onto a role', function () {
    $company = Company::factory()->create();
    $admin = actingUser();
    $admin->update(['company_id' => $company->id]);
    grantPermission($admin, 'identity.roles.manage', $company->id);

    $role = Role::factory()->create(['company_id' => $company->id]);
    $permissionA = Permission::factory()->create();
    $permissionB = Permission::factory()->create();

    $response = $this->patchJson("/api/companies/{$company->id}/roles/{$role->id}/permissions", [
        'permission_ids' => [$permissionA->id, $permissionB->id],
    ]);

    $response->assertStatus(200);
    expect($role->permissions()->count())->toBe(2);
});

test('a role-permission grant can carry a data-scope restriction reusing the Phase 2 vocabulary', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->for($company)->create();

    $role = Role::factory()->create(['company_id' => $company->id]);
    $permission = Permission::factory()->create();
    $role->permissions()->attach($permission->id);

    $rolePermission = $role->fresh()->permissions()->wherePivot('permission_id', $permission->id)->first();
    // Fetch the actual role_permissions pivot row id for the scope FK.
    $rolePermissionId = RolePermission::query()
        ->where('role_id', $role->id)
        ->where('permission_id', $permission->id)
        ->value('id');

    $branchScopeType = DataScopeType::query()->firstOrCreate(
        ['key' => DataScopeType::BRANCH],
        ['label' => 'Branch', 'is_active' => true],
    );

    $scope = RolePermissionScope::query()->create([
        'role_permission_id' => $rolePermissionId,
        'data_scope_type_id' => $branchScopeType->id,
        'scope_target_id' => $branch->id,
    ]);

    expect($scope->dataScopeType->key)->toBe(DataScopeType::BRANCH);
    expect($scope->scope_target_id)->toBe($branch->id);
});
