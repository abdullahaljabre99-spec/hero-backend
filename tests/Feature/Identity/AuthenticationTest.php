<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('login requires both email and password', function () {
    $response = $this->postJson('/api/login', []);

    $response->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['email', 'password'], 'request_id']);
    $response->assertJsonMissingPath('token');
});

test('a user can log in with valid credentials and receive a token', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);

    $response = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ]);

    $response->assertStatus(200);
    $response->assertJsonStructure(['token', 'user' => ['id', 'email']]);
});

test('login fails with invalid credentials', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);

    $response = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertStatus(401);
    $response->assertJsonStructure(['message', 'errors', 'request_id']);
});

test('login fails for an inactive user', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123'), 'status' => 'inactive']);

    $response = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ]);

    $response->assertStatus(401);
});

test('a logged-in user can retrieve their own identity via a real issued token', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);

    $login = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ]);

    $token = $login->json('token');

    $response = $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/user');

    $response->assertStatus(200);
    $response->assertJsonPath('id', $user->id);
});

test('the identity response contains the authenticated user without password fields', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);
    $login = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ]);
    $login->assertOk();
    $token = $login->json('token');

    $this->app['auth']->forgetGuards();
    $identity = $this->withToken($token)->getJson('/api/user');

    $identity->assertOk()
        ->assertJsonPath('id', $user->id)
        ->assertJsonPath('email', $user->email)
        ->assertJsonMissingPath('password')
        ->assertJsonMissingPath('remember_token');
});

test('an invalid bearer token cannot access an authenticated api route', function () {
    $this->withToken('invalid-token')->getJson('/api/user')->assertUnauthorized();
});

test('logout revokes the current token', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);
    $token = $user->createToken('api')->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/logout')
        ->assertStatus(204);

    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/user')
        ->assertStatus(401);
});

test('an authenticated user without employee permission is denied access to the employee endpoint', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create([
        'company_id' => $company->id,
        'password' => bcrypt('secret123'),
    ]);
    $login = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ]);
    $login->assertOk();

    $this->app['auth']->forgetGuards();
    $this->withToken($login->json('token'))
        ->getJson("/api/companies/{$company->id}/employees")
        ->assertForbidden();
});

test('a valid token cannot access another company employee endpoint', function () {
    $ownCompany = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $user = User::factory()->create([
        'company_id' => $ownCompany->id,
        'password' => bcrypt('secret123'),
    ]);
    $login = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ]);
    $login->assertOk();

    $this->app['auth']->forgetGuards();
    $this->withToken($login->json('token'))
        ->getJson("/api/companies/{$otherCompany->id}/employees")
        ->assertForbidden();
});
