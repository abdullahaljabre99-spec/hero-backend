<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/** F-10 — target user, role and route company must all agree; failures are deliberate 403/404, never DB errors. */
function f10World(): array
{
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $admin = actingUser();
    joinCompany($admin, $a);
    grantPermission($admin, 'identity.user_roles.assign', $a->id);

    return [$a, $b, $admin, Role::factory()->create(['company_id' => $a->id]), User::factory()->create(['company_id' => $b->id])];
}

it('refuses a company-A role for a company-B user through the company-A route with a 403 and no change', function () {
    [$a, , , $roleA, $userB] = f10World();
    $before = DB::table('user_roles')->count();

    $this->postJson("/api/companies/{$a->id}/users/{$userB->id}/roles", ['role_id' => $roleA->id])->assertStatus(403);

    expect(DB::table('user_roles')->count())->toBe($before);
});

it('refuses to revoke a role from a user of another company with a 403', function () {
    [$a, , , $roleA, $userB] = f10World();

    $this->deleteJson("/api/companies/{$a->id}/users/{$userB->id}/roles/{$roleA->id}")->assertStatus(403);
});

it('refuses listing the roles of a user that is not in the route company', function () {
    [$a, , , , $userB] = f10World();

    $this->getJson("/api/companies/{$a->id}/users/{$userB->id}/roles")->assertStatus(403);
});

it('refuses acting through another company route the actor does not belong to', function () {
    [, $b, , , $userB] = f10World();
    $roleB = Role::factory()->create(['company_id' => $b->id]);

    $this->postJson("/api/companies/{$b->id}/users/{$userB->id}/roles", ['role_id' => $roleB->id])->assertStatus(403);
    expect(DB::table('user_roles')->where('user_id', $userB->id)->count())->toBe(0);
});

it('still assigns a same-company role to a same-company user', function () {
    [$a, , , $roleA] = f10World();
    $target = User::factory()->create(['company_id' => $a->id]);

    $this->postJson("/api/companies/{$a->id}/users/{$target->id}/roles", ['role_id' => $roleA->id])->assertStatus(201);
    $this->deleteJson("/api/companies/{$a->id}/users/{$target->id}/roles/{$roleA->id}")->assertStatus(204);
});

it('keeps the explicit platform-admin flow for platform roles', function () {
    $admin = actingUser();
    grantPlatformAdmin($admin);
    $platformRole = Role::factory()->create(['company_id' => null]);
    $target = User::factory()->create(['company_id' => Company::factory()->create()->id]);

    $this->postJson("/api/platform/users/{$target->id}/roles", ['role_id' => $platformRole->id])->assertStatus(201);
});
