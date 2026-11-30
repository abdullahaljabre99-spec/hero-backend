<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a user holding identity.permissions.view can list permissions', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ['identity.permissions.view']);
    Permission::factory()->create();

    $this->getJson('/api/permissions')->assertStatus(200);
});

test('an authenticated user without an identity permission cannot list permissions (F-13)', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    Permission::factory()->create();

    $this->getJson('/api/permissions')->assertStatus(403);
});

test('a non-platform-admin cannot create a permission', function () {
    actingUser();

    $this->postJson('/api/permissions', ['key' => 'custom.test', 'label' => 'Custom Test'])
        ->assertStatus(403);
});

test('a platform admin can create and update a permission', function () {
    $user = actingUser();
    grantPlatformAdmin($user);

    $create = $this->postJson('/api/permissions', ['key' => 'custom.test', 'label' => 'Custom Test']);
    $create->assertStatus(201);

    $id = $create->json('data.id');

    $this->patchJson("/api/permissions/{$id}", ['label' => 'Updated Label'])
        ->assertStatus(200)
        ->assertJsonPath('data.label', 'Updated Label');
});

test('permission keys must be unique', function () {
    $user = actingUser();
    grantPlatformAdmin($user);
    Permission::factory()->create(['key' => 'dup.key']);

    $this->postJson('/api/permissions', ['key' => 'dup.key', 'label' => 'Duplicate'])
        ->assertStatus(422);
});
