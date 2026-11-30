<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A company administrator: member of company A with company-scoped identity management only. */
function escalationActor(Company $a): User
{
    $user = joinCompany(actingUser(), $a);
    grantPermission($user, 'identity.roles.manage', $a->id);
    grantPermission($user, 'identity.roles.view', $a->id);

    return $user;
}

function platformPermission(): Permission
{
    return Permission::query()->firstOrCreate(['key' => 'platform.identity.manage'], ['label' => 'platform', 'status' => 'active']);
}

function companyRole(Company $company, string $code = 'OPS'): Role
{
    return Role::query()->create(['company_id' => $company->id, 'name' => $code, 'code' => $code, 'status' => 'active']);
}

test('a company administrator cannot give a company role platform permissions', function () {
    $a = Company::factory()->create();
    escalationActor($a);
    $role = companyRole($a);
    $platform = platformPermission();

    $this->patchJson("/api/companies/{$a->id}/roles/{$role->id}/permissions", ['permission_ids' => [$platform->id]])
        ->assertStatus(403);

    expect($role->permissions()->count())->toBe(0);
});

test('mixing a platform permission into an otherwise valid company permission set is refused as a whole', function () {
    $a = Company::factory()->create();
    escalationActor($a);
    $role = companyRole($a);
    $ok = Permission::query()->create(['key' => 'employees.view', 'label' => 'x', 'status' => 'active']);

    $this->patchJson("/api/companies/{$a->id}/roles/{$role->id}/permissions", ['permission_ids' => [$ok->id, platformPermission()->id]])
        ->assertStatus(403);
    expect($role->permissions()->count())->toBe(0);
});

test('a company administrator can still manage ordinary company permissions', function () {
    $a = Company::factory()->create();
    escalationActor($a);
    $role = companyRole($a);
    $ok = Permission::query()->create(['key' => 'employees.view', 'label' => 'x', 'status' => 'active']);

    $this->patchJson("/api/companies/{$a->id}/roles/{$role->id}/permissions", ['permission_ids' => [$ok->id]])->assertOk();
    expect($role->permissions()->pluck('key')->all())->toBe(['employees.view']);
});

test('a platform permission sitting on a company role confers no platform power and reaches no other company', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $user = escalationActor($a);

    // Simulate every other way such a row could appear (legacy data, direct write, another bug).
    $role = companyRole($a, 'SNEAKY');
    $role->permissions()->attach(platformPermission()->id);
    $user->roles()->attach($role->id, ['company_id' => $a->id]);
    $user->roles()->attach($role->id, ['company_id' => null]); // even assigned at platform level, the role is not a platform role

    expect($user->hasPermission('platform.identity.manage'))->toBeFalse();
    $this->getJson("/api/companies/{$b->id}/branches")->assertStatus(403);
    $this->getJson("/api/companies/{$b->id}")->assertStatus(403);
    $this->postJson('/api/platform/roles', ['name' => 'P', 'code' => 'P'])->assertStatus(403);
});

test('a company administrator cannot create or assign platform roles or touch them through the company routes', function () {
    $a = Company::factory()->create();
    $user = escalationActor($a);
    $platformRole = Role::query()->create(['company_id' => null, 'name' => 'Platform Admin', 'code' => 'PA', 'status' => 'active']);
    $platformRole->permissions()->attach(platformPermission()->id);

    $this->postJson('/api/platform/roles', ['name' => 'X', 'code' => 'X'])->assertStatus(403);
    $this->postJson("/api/platform/users/{$user->id}/roles", ['role_id' => $platformRole->id])->assertStatus(403);
    $this->postJson("/api/companies/{$a->id}/users/{$user->id}/roles", ['role_id' => $platformRole->id])->assertStatus(403);
    $harmless = Permission::query()->create(['key' => 'employees.view', 'label' => 'x', 'status' => 'active']);
    $this->patchJson("/api/companies/{$a->id}/roles/{$platformRole->id}/permissions", ['permission_ids' => [$harmless->id]])->assertStatus(403);

    expect($user->fresh()->hasPermission('platform.identity.manage'))->toBeFalse()
        ->and($platformRole->permissions()->count())->toBe(1);
});

test('a company role cannot be promoted to a platform role through the update endpoint', function () {
    $a = Company::factory()->create();
    escalationActor($a);
    $role = companyRole($a);

    $this->patchJson("/api/companies/{$a->id}/roles/{$role->id}", ['name' => 'Renamed', 'company_id' => null])->assertOk();

    expect($role->fresh()->company_id)->toBe($a->id);
});

test('legitimate platform administration keeps working', function () {
    $a = Company::factory()->create();
    $admin = actingUser();
    grantPlatformAdmin($admin);
    $platformRole = Role::query()->create(['company_id' => null, 'name' => 'Ops', 'code' => 'OPS-P', 'status' => 'active']);

    // A platform administrator may create platform roles, give them platform permissions and assign them.
    $this->postJson('/api/platform/roles', ['name' => 'Another', 'code' => 'ANOTHER'])->assertStatus(201);
    $this->postJson("/api/platform/users/{$admin->id}/roles", ['role_id' => $platformRole->id])->assertStatus(201);
    $this->getJson("/api/companies/{$a->id}/branches")->assertStatus(403);
    $this->getJson("/api/companies/{$a->id}")->assertOk();
});
