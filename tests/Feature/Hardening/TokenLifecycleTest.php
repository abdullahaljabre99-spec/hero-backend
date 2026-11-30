<?php

use App\Application\Actions\Attendance\IssueDeviceIngestTokenAction;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
 * F-07 — Sanctum token lifetime and active-user enforcement. These tests use REAL bearer tokens issued
 * by POST /api/login (not Sanctum::actingAs) so the whole token pipeline is exercised.
 */

uses(RefreshDatabase::class);

function f07Login(string $email = 'ana@example.test', string $password = 'S3cret-pass!'): array
{
    $company = Company::factory()->create();
    $user = User::factory()->create(['email' => $email, 'password' => Hash::make($password), 'company_id' => $company->id, 'status' => 'active']);
    $response = test()->postJson('/api/login', ['email' => $email, 'password' => $password]);
    $response->assertOk();

    return [$user, $response->json('token'), $response];
}

/** Each request in a test shares the app instance: forget the resolved guard user between calls. */
function f07Get(string $token, string $uri = '/api/user')
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->getJson($uri);
}

it('issues a token with a documented, configurable lifetime', function () {
    [, , $response] = f07Login();

    expect(config('sanctum.expiration'))->toBe(480)
        ->and($response->json('expires_in_minutes'))->toBe(480);
});

it('lets a normal active user use the token', function () {
    [$user, $token] = f07Login();

    f07Get($token)->assertOk()->assertJsonPath('id', $user->id);
});

it('rejects an expired token with the standard 401 envelope', function () {
    [, $token] = f07Login();

    $this->travel(481)->minutes();

    f07Get($token)->assertStatus(401)->assertJsonStructure(['message', 'errors', 'request_id']);
});

it('still accepts the token just before it expires', function () {
    [, $token] = f07Login();

    $this->travel(479)->minutes();

    f07Get($token)->assertOk();
});

it('refuses an existing token once the user is disabled, even if the token row survives', function () {
    [$user, $token] = f07Login();
    expect($user->tokens()->count())->toBe(1);

    // Bypass the model hook (raw update) to prove the middleware itself enforces the status.
    DB::table('users')->where('id', $user->id)->update(['status' => 'inactive']);

    f07Get($token)->assertStatus(401)->assertJsonPath('message', 'This account is inactive.');
});

it('revokes every personal access token when the account is disabled through the model', function () {
    [$user, $token] = f07Login();
    $user->createToken('second');
    expect($user->tokens()->count())->toBe(2);

    $user->update(['status' => 'inactive']);

    expect($user->tokens()->count())->toBe(0);
    f07Get($token)->assertStatus(401);
});

it('revokes tokens on a password change', function () {
    [$user, $token] = f07Login();

    $user->update(['password' => Hash::make('Another-pass-1!')]);

    expect($user->tokens()->count())->toBe(0);
    f07Get($token)->assertStatus(401);
});

it('does not revoke tokens on an unrelated profile change', function () {
    [$user, $token] = f07Login();

    $user->update(['name' => 'Renamed']);

    expect($user->tokens()->count())->toBe(1);
    f07Get($token)->assertOk();
});

it('blocks a disabled user from logging in', function () {
    [$user] = f07Login();
    $user->update(['status' => 'inactive']);

    $this->postJson('/api/login', ['email' => 'ana@example.test', 'password' => 'S3cret-pass!'])->assertStatus(401);
});

it('revokes the token on logout', function () {
    [, $token] = f07Login();

    app('auth')->forgetGuards();
    $this->withToken($token)->postJson('/api/logout')->assertNoContent();

    f07Get($token)->assertStatus(401);
    expect(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('leaves attendance-device authentication untouched when a user is disabled', function () {
    [$user] = f07Login();
    $company = Company::factory()->create();
    $device = AttendanceDevice::factory()->create(['company_id' => $company->id]);
    $deviceToken = app(IssueDeviceIngestTokenAction::class)->execute($device);

    $user->update(['status' => 'inactive']);
    app('auth')->forgetGuards();

    $status = $this->postJson('/api/attendance/device-ingest', ['movements' => []], ['X-Device-Token' => $deviceToken])->status();

    expect($status)->not->toBe(401)->and($status)->not->toBe(403);
    expect($device->refresh()->ingest_token_hash)->toBe(hash('sha256', $deviceToken));
});
