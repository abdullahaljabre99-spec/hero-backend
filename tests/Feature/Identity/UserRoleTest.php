<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an authorized company admin can assign a company role to a user in the same company', function () {
    $company = Company::factory()->create();
    $admin = actingUser();
    $admin->update(['company_id' => $company->id]);
    grantPermission($admin, 'identity.user_roles.assign', $company->id);

    $target = User::factory()->create(['company_id' => $company->id]);
    $role = Role::factory()->create(['company_id' => $company->id]);

    $response = $this->postJson("/api/companies/{$company->id}/users/{$target->id}/roles", [
        'role_id' => $role->id,
    ]);

    $response->assertStatus(201);
    expect($target->roles()->wherePivot('company_id', $company->id)->where('roles.id', $role->id)->exists())->toBeTrue();
});

test('a company user cannot assign roles to a user in a different company', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $admin = actingUser();
    $admin->update(['company_id' => $companyA->id]);
    grantPermission($admin, 'identity.user_roles.assign', $companyA->id);

    $targetInB = User::factory()->create(['company_id' => $companyB->id]);
    $roleInB = Role::factory()->create(['company_id' => $companyB->id]);

    // Attempting through company A's own route with a role that belongs
    // to company B must fail — the policy's company match check rejects
    // it regardless of the target user's own company.
    $response = $this->postJson("/api/companies/{$companyA->id}/users/{$targetInB->id}/roles", [
        'role_id' => $roleInB->id,
    ]);

    $response->assertStatus(403);
});

test('a company-scoped user cannot escalate by assigning a platform role', function () {
    $company = Company::factory()->create();
    $admin = actingUser();
    $admin->update(['company_id' => $company->id]);
    grantPermission($admin, 'identity.user_roles.assign', $company->id);
    // Deliberately NOT granted platform.identity.manage.

    $target = User::factory()->create(['company_id' => $company->id]);
    $platformRole = Role::factory()->platform()->create();

    $response = $this->postJson("/api/platform/users/{$target->id}/roles", [
        'role_id' => $platformRole->id,
    ]);

    $response->assertStatus(403);
    expect($target->roles()->wherePivotNull('company_id')->where('roles.id', $platformRole->id)->exists())->toBeFalse();
});

test('a platform admin can assign a platform role', function () {
    $admin = actingUser();
    grantPlatformAdmin($admin);

    $target = User::factory()->create();
    $platformRole = Role::factory()->platform()->create();

    $response = $this->postJson("/api/platform/users/{$target->id}/roles", [
        'role_id' => $platformRole->id,
    ]);

    $response->assertStatus(201);
});

test('inactive roles do not grant permissions and cannot be assigned', function () {
    $company = Company::factory()->create();
    $admin = actingUser();
    $admin->update(['company_id' => $company->id]);
    grantPermission($admin, 'identity.user_roles.assign', $company->id);
    grantPlatformAdmin($admin);

    $target = User::factory()->create(['company_id' => $company->id]);
    $inactiveRole = Role::factory()->create([
        'company_id' => $company->id,
        'status' => 'inactive',
    ]);
    $permission = Permission::factory()->create(['key' => 'inactive.role.permission']);
    $inactiveRole->permissions()->attach($permission->id);
    $target->roles()->attach($inactiveRole->id, ['company_id' => $company->id]);

    expect($target->hasRole($inactiveRole->code, $company->id))->toBeFalse()
        ->and($target->hasPermission($permission->key, $company->id))->toBeFalse();

    $companyTarget = User::factory()->create(['company_id' => $company->id]);
    $this->postJson("/api/companies/{$company->id}/users/{$companyTarget->id}/roles", [
        'role_id' => $inactiveRole->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('role_id');
    $this->assertDatabaseMissing('user_roles', [
        'user_id' => $companyTarget->id,
        'role_id' => $inactiveRole->id,
        'company_id' => $company->id,
    ]);

    $inactivePlatformRole = Role::factory()->platform()->create(['status' => 'inactive']);
    $this->postJson("/api/platform/users/{$companyTarget->id}/roles", [
        'role_id' => $inactivePlatformRole->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('role_id');
    $this->assertDatabaseMissing('user_roles', [
        'user_id' => $companyTarget->id,
        'role_id' => $inactivePlatformRole->id,
        'company_id' => null,
    ]);
});

test('permissions are granted only by active roles when a user has mixed role status', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $activeRole = Role::factory()->create(['company_id' => $company->id, 'status' => 'active']);
    $inactiveRole = Role::factory()->create(['company_id' => $company->id, 'status' => 'inactive']);
    $activePermission = Permission::factory()->create(['key' => 'active.role.permission']);
    $inactivePermission = Permission::factory()->create(['key' => 'inactive.role.permission']);

    $activeRole->permissions()->attach($activePermission->id);
    $inactiveRole->permissions()->attach($inactivePermission->id);
    $user->roles()->attach([
        $activeRole->id => ['company_id' => $company->id],
        $inactiveRole->id => ['company_id' => $company->id],
    ]);

    expect($user->hasPermission($activePermission->key, $company->id))->toBeTrue()
        ->and($user->hasPermission($inactivePermission->key, $company->id))->toBeFalse();
});

test('deactivating one role preserves permissions from another active role', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $roleToDisable = Role::factory()->create(['company_id' => $company->id, 'status' => 'active']);
    $remainingRole = Role::factory()->create(['company_id' => $company->id, 'status' => 'active']);
    $disabledPermission = Permission::factory()->create(['key' => 'disabled.role.permission']);
    $remainingPermission = Permission::factory()->create(['key' => 'remaining.role.permission']);

    $roleToDisable->permissions()->attach($disabledPermission->id);
    $remainingRole->permissions()->attach($remainingPermission->id);
    $user->roles()->attach([
        $roleToDisable->id => ['company_id' => $company->id],
        $remainingRole->id => ['company_id' => $company->id],
    ]);

    $roleToDisable->update(['status' => 'inactive']);

    expect($user->hasPermission($disabledPermission->key, $company->id))->toBeFalse()
        ->and($user->hasPermission($remainingPermission->key, $company->id))->toBeTrue();
});

test('role assignment APIs validate missing role IDs', function () {
    $company = Company::factory()->create();
    $admin = actingUser();
    $admin->update(['company_id' => $company->id]);
    grantPermission($admin, 'identity.user_roles.assign', $company->id);
    grantPlatformAdmin($admin);

    $target = User::factory()->create(['company_id' => $company->id]);
    $missingRoleId = 999999;

    $this->postJson("/api/companies/{$company->id}/users/{$target->id}/roles", [
        'role_id' => $missingRoleId,
    ])->assertUnprocessable()->assertJsonValidationErrors('role_id');

    $this->postJson("/api/platform/users/{$target->id}/roles", [
        'role_id' => $missingRoleId,
    ])->assertUnprocessable()->assertJsonValidationErrors('role_id');

    $this->assertDatabaseMissing('user_roles', [
        'user_id' => $target->id,
        'role_id' => $missingRoleId,
    ]);
});

test('an authorized admin can remove a role from a user', function () {
    $company = Company::factory()->create();
    $admin = actingUser();
    $admin->update(['company_id' => $company->id]);
    grantPermission($admin, 'identity.user_roles.assign', $company->id);

    $target = User::factory()->create(['company_id' => $company->id]);
    $role = Role::factory()->create(['company_id' => $company->id]);
    $target->roles()->attach($role->id, ['company_id' => $company->id]);

    $this->deleteJson("/api/companies/{$company->id}/users/{$target->id}/roles/{$role->id}")
        ->assertStatus(204);

    expect($target->roles()->wherePivot('company_id', $company->id)->where('roles.id', $role->id)->exists())->toBeFalse();
});

test('a user cannot assign roles to themselves without the assign permission', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    // No identity.user_roles.assign permission granted.

    $role = Role::factory()->create(['company_id' => $company->id]);

    $this->postJson("/api/companies/{$company->id}/users/{$user->id}/roles", ['role_id' => $role->id])
        ->assertStatus(403);
});
