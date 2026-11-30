<?php

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function platformIdentityAdmin(): User
{
    test()->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['company_id' => null]);
    $role = Role::query()->where('code', 'platform-admin')->whereNull('company_id')->firstOrFail();
    $user->roles()->attach($role->id, ['company_id' => null]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

it('lists, creates, reads, and updates platform-managed accounts', function () {
    platformIdentityAdmin();

    $companyUser = User::factory()->create(['name' => 'Company User', 'company_id' => null]);
    $this->postJson('/api/platform/users', [
        'name' => 'Managed User',
        'email' => 'managed@example.test',
        'password' => 'ManagedPassword123',
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Managed User')
        ->assertJsonPath('data.status', 'active');

    $createdUser = User::query()->where('email', 'managed@example.test')->firstOrFail();

    $this->getJson('/api/platform/users?search=Managed&account_scope=platform')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $createdUser->id);

    $this->getJson('/api/platform/users/'.$createdUser->id)
        ->assertOk()
        ->assertJsonPath('data.email', 'managed@example.test');

    $this->patchJson('/api/platform/users/'.$createdUser->id, [
        'name' => 'Updated Managed User',
        'status' => 'inactive',
    ])->assertOk()
        ->assertJsonPath('data.name', 'Updated Managed User')
        ->assertJsonPath('data.status', 'inactive');

    $this->getJson('/api/platform/users?status=inactive')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $createdUser->id);

    $this->patchJson('/api/platform/users/'.$createdUser->id, ['company_id' => 999])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('company_id');

    $this->postJson('/api/platform/users', [
        'name' => 'Unscoped User',
        'email' => 'unscoped@example.test',
        'password' => 'UnscopedPassword123',
        'employee_id' => 12,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('employee_id');

    expect($companyUser->id)->not->toBe($createdUser->id);
});

it('reads platform role assignments and manages platform role metadata and permissions safely', function () {
    $admin = platformIdentityAdmin();
    $target = User::factory()->create(['company_id' => null]);
    $role = Role::query()->create([
        'company_id' => null,
        'name' => 'Platform Support',
        'code' => 'platform-support',
        'status' => 'active',
    ]);
    $identityPermission = Permission::query()->firstOrCreate(
        ['key' => 'platform.identity.manage'],
        ['label' => 'Manage platform identity', 'status' => 'active'],
    );
    $role->permissions()->attach($identityPermission->id);

    $this->postJson('/api/platform/users/'.$target->id.'/roles', ['role_id' => $role->id])
        ->assertCreated();
    $assignedRolesResponse = $this->getJson('/api/platform/users/'.$target->id.'/roles');
    expect($assignedRolesResponse->status())->toBe(200, $assignedRolesResponse->getContent());
    $assignedRolesResponse->assertJsonPath('data.0.role_id', $role->id);

    $roleReadResponse = $this->getJson('/api/platform/roles/'.$role->id);
    expect($roleReadResponse->status())->toBe(200, $roleReadResponse->getContent());
    $roleReadResponse->assertJsonPath('data.permissions.0.key', 'platform.identity.manage');

    $roleUpdateResponse = $this->patchJson('/api/platform/roles/'.$role->id, ['name' => 'Platform Identity Admin']);
    expect($roleUpdateResponse->status())->toBe(200, $roleUpdateResponse->getContent());
    $roleUpdateResponse->assertJsonPath('data.name', 'Platform Identity Admin');
    $this->getJson('/api/platform/roles/'.$role->id)
        ->assertOk()
        ->assertJsonPath('data.name', 'Platform Identity Admin');

    $this->patchJson('/api/platform/roles/'.$role->id.'/permissions', [
        'permission_ids' => [$identityPermission->id],
    ])->assertOk()
        ->assertJsonPath('data.permissions.0.key', 'platform.identity.manage');
    $this->getJson('/api/platform/roles/'.$role->id)
        ->assertOk()
        ->assertJsonPath('data.permissions.0.key', 'platform.identity.manage');

    $this->patchJson('/api/platform/roles/'.$role->id.'/permissions', [
        'permission_ids' => [],
    ])->assertOk()
        ->assertJsonCount(0, 'data.permissions');
    $this->getJson('/api/platform/roles/'.$role->id)
        ->assertOk()
        ->assertJsonCount(0, 'data.permissions');

    $billingPermission = Permission::query()->firstOrCreate(
        ['key' => 'platform.billing.manage'],
        ['label' => 'Manage platform billing', 'status' => 'active'],
    );
    $admin->roles()->detach();
    $identityRole = Role::query()->create([
        'company_id' => null,
        'name' => 'Identity Only',
        'code' => 'identity-only',
        'status' => 'active',
    ]);
    $identityRole->permissions()->attach($identityPermission->id);
    $admin->roles()->attach($identityRole->id, ['company_id' => null]);
    Sanctum::actingAs($admin, ['*']);

    $this->patchJson('/api/platform/roles/'.$role->id.'/permissions', [
        'permission_ids' => [$billingPermission->id],
    ])->assertForbidden();

    expect($admin->hasPermission('platform.billing.manage'))->toBeFalse();

    $this->deleteJson('/api/platform/roles/'.$role->id)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role');
    $this->deleteJson('/api/platform/users/'.$target->id.'/roles/'.$role->id)
        ->assertNoContent();
    $this->deleteJson('/api/platform/roles/'.$role->id)->assertNoContent();
});

it('prevents disabling the only role assigned to active platform administrators', function () {
    $admin = platformIdentityAdmin();
    $platformAdminRole = Role::query()
        ->where('code', 'platform-admin')
        ->whereNull('company_id')
        ->firstOrFail();
    $target = User::factory()->create(['company_id' => null]);
    $target->roles()->attach($platformAdminRole->id, ['company_id' => null]);

    $this->deleteJson('/api/platform/users/'.$target->id.'/roles/'.$platformAdminRole->id)
        ->assertNoContent();

    $this->patchJson('/api/platform/roles/'.$platformAdminRole->id, ['status' => 'inactive'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role');

    $this->deleteJson('/api/platform/users/'.$admin->id.'/roles/'.$platformAdminRole->id)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role');
});

it('denies platform account and assignment reads without platform identity permission', function () {
    $actor = actingUser();
    $target = User::factory()->create(['company_id' => null]);

    $this->getJson('/api/platform/users')->assertForbidden();
    $this->getJson('/api/platform/users/'.$target->id.'/roles')->assertForbidden();

    expect($actor->hasPermission('platform.identity.manage'))->toBeFalse();
});
