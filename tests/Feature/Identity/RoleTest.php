<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a user with identity.roles.manage can create a company role', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'identity.roles.manage', $company->id);

    $response = $this->postJson("/api/companies/{$company->id}/roles", [
        'name' => 'HR Manager',
        'code' => 'HR-MANAGER',
    ]);

    $response->assertStatus(201);
    $response->assertJsonPath('data.code', 'HR-MANAGER');
    $response->assertJsonPath('data.is_platform_role', false);
});

test('a user without identity.roles.manage cannot create a company role', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);

    $response = $this->postJson("/api/companies/{$company->id}/roles", [
        'name' => 'HR Manager',
        'code' => 'HR-MANAGER',
    ]);

    $response->assertStatus(403);
});

test('company administrators cannot name a company role as a platform role', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'identity.roles.manage', $company->id);

    $this->postJson("/api/companies/{$company->id}/roles", [
        'name' => 'Platform Super Admin',
        'code' => 'platform-superadmin-alaa',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('code');

    $role = Role::factory()->create(['company_id' => $company->id, 'code' => 'LOCAL-ROLE']);
    $this->patchJson("/api/companies/{$company->id}/roles/{$role->id}", [
        'code' => 'platform-admin',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('code');
});

test('company A user cannot manage a role belonging to company B', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $user = actingUser();
    $user->update(['company_id' => $companyA->id]);
    grantPermission($user, 'identity.roles.manage', $companyA->id);

    $roleB = Role::factory()->create(['company_id' => $companyB->id]);

    // Route-level tenant isolation: role B does not belong to company A's
    // scoped binding, so this must 404 before the policy even runs.
    $this->getJson("/api/companies/{$companyA->id}/roles/{$roleB->id}")->assertStatus(404);

    // Direct attempt via company B's own (correct) route is a pure
    // authorization check: user A has no permission scoped to company B.
    $this->getJson("/api/companies/{$companyB->id}/roles/{$roleB->id}")->assertStatus(403);
});

test('only a platform admin can create a platform role', function () {
    $user = actingUser();

    $this->postJson('/api/platform/roles', ['name' => 'Platform Support', 'code' => 'PLATFORM-SUPPORT'])
        ->assertStatus(403);

    grantPlatformAdmin($user);

    $response = $this->postJson('/api/platform/roles', ['name' => 'Platform Support', 'code' => 'PLATFORM-SUPPORT']);

    $response->assertStatus(201);
    $response->assertJsonPath('data.is_platform_role', true);
});

test('role code uniqueness is scoped per company, not global', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    Role::factory()->create(['company_id' => $companyA->id, 'code' => 'SAME-CODE']);

    $user = actingUser();
    $user->update(['company_id' => $companyB->id]);
    grantPermission($user, 'identity.roles.manage', $companyB->id);

    // Same code, different company — must be allowed.
    $response = $this->postJson("/api/companies/{$companyB->id}/roles", [
        'name' => 'Some Role',
        'code' => 'SAME-CODE',
    ]);

    $response->assertStatus(201);
});
