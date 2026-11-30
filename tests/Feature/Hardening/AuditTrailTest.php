<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('changing a role\'s permissions and assigning roles leave an immutable audit trail', function () {
    $a = Company::factory()->create();
    $actor = joinCompany(actingUser(), $a);
    grantPermission($actor, 'identity.roles.manage', $a->id);
    grantPermission($actor, 'identity.user_roles.assign', $a->id);
    $target = joinCompany(User::factory()->create(), $a);
    $role = Role::query()->create(['company_id' => $a->id, 'name' => 'Ops', 'code' => 'OPS', 'status' => 'active']);
    $perm = Permission::query()->create(['key' => 'employees.view', 'label' => 'x', 'status' => 'active']);

    $this->patchJson("/api/companies/{$a->id}/roles/{$role->id}/permissions", ['permission_ids' => [$perm->id]])->assertOk();
    $this->postJson("/api/companies/{$a->id}/users/{$target->id}/roles", ['role_id' => $role->id])->assertStatus(201);
    $this->deleteJson("/api/companies/{$a->id}/users/{$target->id}/roles/{$role->id}")->assertStatus(204);

    $logs = AuditLog::query()->orderBy('id')->get();
    expect($logs->pluck('operation')->all())->toBe([
        'identity.role.permissions_synced', 'identity.user_role.assigned', 'identity.user_role.revoked',
    ])
        ->and($logs->every(fn ($l) => $l->company_id === $a->id && $l->actor_user_id === $actor->id && $l->result === 'success'))->toBeTrue()
        ->and($logs[0]->old_values)->toBe(['permissions' => []])
        ->and($logs[0]->new_values)->toBe(['permissions' => ['employees.view']])
        ->and($logs[1]->new_values)->toEqual(['role_id' => $role->id, 'scope' => 'company']); // MySQL JSON reorders keys

    expect(fn () => $logs[0]->update(['operation' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => $logs[0]->delete())->toThrow(LogicException::class);
});

test('a refused escalation attempt writes no audit row and changes nothing', function () {
    $a = Company::factory()->create();
    $actor = joinCompany(actingUser(), $a);
    grantPermission($actor, 'identity.roles.manage', $a->id);
    $role = Role::query()->create(['company_id' => $a->id, 'name' => 'Ops', 'code' => 'OPS', 'status' => 'active']);
    $platform = Permission::query()->firstOrCreate(['key' => 'platform.identity.manage'], ['label' => 'p', 'status' => 'active']);

    $this->patchJson("/api/companies/{$a->id}/roles/{$role->id}/permissions", ['permission_ids' => [$platform->id]])->assertStatus(403);

    expect(AuditLog::query()->count())->toBe(0)->and($role->permissions()->count())->toBe(0);
});
