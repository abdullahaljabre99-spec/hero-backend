<?php

use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost:5173');
});

test('sanctum csrf cookie is accessible to the local frontend origin', function () {
    $this->get('/sanctum/csrf-cookie')
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

test('stateful spa mutations reject requests without a csrf token', function () {
    $this->app['env'] = 'local';

    $this->postJson('/api/spa/login', [
        'email' => 'user@example.test',
        'password' => 'secret123',
    ])->assertStatus(419);
});

test('spa login creates an identity session without returning a token', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);
    $sessionKey = Auth::guard('identity')->getName();
    $previousSessionId = $this->app['session']->driver()->getId();

    $response = $this->postJson('/api/spa/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ]);

    $response->assertOk()
        ->assertExactJson([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'company_id' => $user->company_id,
                'employee_id' => $user->employee_id,
                'roles' => [],
                'permissions' => [],
                'data_scopes' => [],
            ],
        ])
        ->assertSessionHas($sessionKey, $user->getAuthIdentifier())
        ->assertCookie(config('session.cookie'));

    expect($this->app['session']->driver()->getId())->not->toBe($previousSessionId);
});

test('spa login rejects an invalid password', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);

    $this->postJson('/api/spa/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertUnauthorized()
        ->assertJsonStructure(['message', 'errors', 'request_id'])
        ->assertJsonMissingPath('token');
});

test('spa login rejects an inactive identity', function () {
    $user = User::factory()->create([
        'password' => bcrypt('secret123'),
        'status' => 'inactive',
    ]);

    $this->postJson('/api/spa/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ])->assertUnauthorized()
        ->assertJsonMissingPath('token');
});

test('spa current user requires an identity session', function () {
    $this->getJson('/api/spa/user')->assertUnauthorized();
});

test('spa current user does not accept a personal access token', function () {
    $user = User::factory()->create();

    $this->withToken($user->createToken('api')->plainTextToken)
        ->getJson('/api/spa/user')
        ->assertUnauthorized();
});

test('spa current user returns only the authenticated identity data', function () {
    $user = User::factory()->create();
    $sessionKey = Auth::guard('identity')->getName();

    $this->withSession([$sessionKey => $user->getAuthIdentifier()])
        ->getJson('/api/spa/user')
        ->assertOk()
        ->assertExactJson([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'company_id' => $user->company_id,
                'employee_id' => $user->employee_id,
                'roles' => [],
                'permissions' => [],
                'data_scopes' => [],
            ],
        ]);
});

test('spa logout invalidates the identity session', function () {
    $user = User::factory()->create();
    $sessionKey = Auth::guard('identity')->getName();

    $this->withSession([$sessionKey => $user->getAuthIdentifier()])
        ->postJson('/api/spa/logout')
        ->assertNoContent()
        ->assertSessionMissing($sessionKey);

    $this->app['auth']->forgetGuards();

    $this->getJson('/api/spa/user')->assertUnauthorized();
});

test('a disabled identity cannot continue using an existing spa session', function () {
    $user = User::factory()->create();
    $sessionKey = Auth::guard('identity')->getName();
    $user->update(['status' => 'inactive']);

    $this->withSession([$sessionKey => $user->getAuthIdentifier()])
        ->getJson('/api/spa/user')
        ->assertUnauthorized();
});

test('the existing api login still issues a personal access token', function () {
    $user = User::factory()->create(['password' => bcrypt('secret123')]);

    $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'secret123',
    ])->assertOk()
        ->assertJsonStructure([
            'token',
            'expires_in_minutes',
            'user' => ['id', 'name', 'email', 'company_id'],
        ]);
});

test('the existing api logout still revokes the current personal access token', function () {
    $user = User::factory()->create();
    $token = $user->createToken('api')->plainTextToken;

    $this->withToken($token)->postJson('/api/logout')->assertNoContent();

    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
});
