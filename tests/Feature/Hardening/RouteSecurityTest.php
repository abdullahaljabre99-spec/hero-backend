<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Public API routes by design (credential exchange). Everything else under /api must demand authentication. */
const HARDENING_PUBLIC_ROUTES = ['api/login'];

test('every API route rejects unauthenticated requests with 401', function () {
    $offenders = [];
    $checked = 0;

    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();
        if (! str_starts_with($uri, 'api/') || in_array($uri, HARDENING_PUBLIC_ROUTES, true)) {
            continue;
        }
        $path = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);

        if ($uri === 'api/companies/{company}/performance-evaluations/{evaluation}/{step}') {
            $path = str_replace('/1/1', '/1/self', $path);
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $status = $this->json($method, $path)->getStatusCode();
            $checked++;
            if ($status !== 401) {
                $offenders[] = "$method $uri => $status";
            }
        }
    }

    expect($checked)->toBeGreaterThan(300)->and($offenders)->toBe([]);
});

test('a user of company A holding every company-level permission can reach no company-scoped route of company B', function () {
    $this->seed(PermissionSeeder::class);
    $a = Company::factory()->create();
    $b = Company::factory()->create();

    $user = User::factory()->create(['company_id' => $a->id]);
    $role = Role::query()->create([
        'company_id' => $a->id, 'name' => 'Everything', 'code' => 'ALL-A', 'status' => 'active',
    ]);
    // Every company-level permission, but NOT the platform-wide ones (those are an explicit, separate bypass).
    $role->permissions()->attach(Permission::query()->where('key', 'not like', 'platform.%')->pluck('id')->all());
    $user->roles()->attach($role->id, ['company_id' => $a->id]);
    Sanctum::actingAs($user, ['*']);

    $offenders = [];
    $checked = 0;
    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();
        if (! str_starts_with($uri, 'api/companies/{company')) {
            continue;
        }
        if (preg_match('/^api\/companies\/\{company[^}]*\}$/', $uri)) {
            continue; // the company resource itself is covered by the company tests
        }
        $path = '/'.preg_replace(['/\{company[^}]*\}/', '/\{[^}]+\}/'], [(string) $b->id, '1'], $uri);

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $status = $this->json($method, $path, [])->getStatusCode();
            $checked++;
            if (! in_array($status, [403, 404], true)) {
                $offenders[] = "$method $uri => $status";
            }
        }
    }

    expect($checked)->toBeGreaterThan(200)->and($offenders)->toBe([]);
});

test('login is rate limited and answers wrong credentials identically for unknown and known accounts', function () {
    $user = User::factory()->create(['email' => 'known@example.com']);

    $unknown = $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password']);
    $known = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong-password']);
    expect($known->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($known->json('message'))->toBe($unknown->json('message'));

    for ($i = 0; $i < 8; $i++) {
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong-password']);
    }
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertStatus(429);
});
