<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Company\Models\Company;
use App\Application\Actions\Company\EnsureHrManagerRole;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\RolePermission;
use App\Domain\Identity\Models\RolePermissionScope;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\DataScopeType;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** F-12 — safe bootstrap and seeding. */
afterEach(fn () => putenv('HERO_BOOTSTRAP_PASSWORD'));

function f12Bootstrap(string $password = 'Str0ng-Passphrase-1', string $email = 'root@hero.test')
{
    putenv("HERO_BOOTSTRAP_PASSWORD={$password}");

    return test()->artisan('hero:bootstrap-platform-admin', ['--name' => 'Root Admin', '--email' => $email]);
}

function f12Payload(array $override = []): array
{
    return array_replace_recursive([
        'company' => ['name' => 'Acme Ltd', 'code' => 'ACME'],
        'admin' => [
            'name' => 'Ada Admin',
            'email' => 'ada@acme.test',
            'password' => 'Another-Str0ng-Pass',
            'phone' => '+15551234567',
            'address' => '123 Example Street',
        ],
    ], $override);
}

it('production-safe seeding creates reference data and no user at all', function () {
    $this->seed(DatabaseSeeder::class);

    expect(User::count())->toBe(0)
        ->and(User::where('email', 'test@example.com')->exists())->toBeFalse()
        ->and(Role::where('code', 'platform-admin')->exists())->toBeTrue();
});

it('creates an HR manager role with company HR permissions for every existing company', function () {
    $this->seed(DatabaseSeeder::class);
    $firstCompany = Company::factory()->create();
    $secondCompany = Company::factory()->create();
    Permission::query()->create([
        'key' => 'company.custom.permission',
        'label' => 'Company custom permission',
        'status' => 'active',
    ]);
    Permission::query()->create([
        'key' => 'platform.test.superuser',
        'label' => 'Platform-only test permission',
        'status' => 'active',
    ]);
    $hrRole = app(EnsureHrManagerRole::class)->execute($firstCompany);
    $employeesView = Permission::query()->where('key', 'employees.view')->firstOrFail();
    $rolePermission = RolePermission::query()
        ->where('role_id', $hrRole->id)
        ->where('permission_id', $employeesView->id)
        ->firstOrFail();
    RolePermissionScope::query()->create([
        'role_permission_id' => $rolePermission->id,
        'data_scope_type_id' => DataScopeType::query()->where('key', DataScopeType::BRANCH)->value('id'),
        'scope_target_id' => 999,
    ]);

    $this->seed(DatabaseSeeder::class);

    foreach ([$firstCompany, $secondCompany] as $company) {
        $role = Role::query()
            ->where('company_id', $company->id)
            ->where('code', config('company_hr_manager_role.code'))
            ->firstOrFail();

        expect($role->name)->toBe(config('company_hr_manager_role.name'))
            ->and($role->status)->toBe('active')
            ->and($role->permissions()->pluck('key')->sort()->values()->all())
            ->toEqual(Permission::query()
                ->where('status', 'active')
                ->where('key', 'not like', 'platform.%')
                ->where('key', '<>', 'employees.scope.direct_reports')
                ->orderBy('key')
                ->pluck('key')
                ->all());
    }

    $firstRole = Role::query()
        ->where('company_id', $firstCompany->id)
        ->where('code', config('company_hr_manager_role.code'))
        ->firstOrFail();

    expect($firstRole->permissions()->where('key', 'platform.identity.manage')->exists())->toBeFalse()
        ->and($firstRole->permissions()->where('key', 'payroll.view')->exists())->toBeTrue()
        ->and($firstRole->permissions()->where('key', 'attendance.devices.ingest_token')->exists())->toBeTrue()
        ->and($firstRole->permissions()->where('key', 'company.custom.permission')->exists())->toBeTrue()
        ->and($firstRole->permissions()->where('key', 'employees.scope.direct_reports')->exists())->toBeFalse()
        ->and($firstRole->permissions()->where('key', 'identity.user_roles.assign')->exists())->toBeTrue();
    expect($firstRole->permissions()->where('key', 'platform.test.superuser')->exists())->toBeFalse();
    expect(RolePermissionScope::query()
        ->whereIn('role_permission_id', RolePermission::query()->select('id')->where('role_id', $firstRole->id))
        ->exists())->toBeFalse();
});

it('the development seeder refuses to run in production and never uses a known password', function () {
    app()->detectEnvironment(fn () => 'production');
    expect(fn () => app(DevelopmentSeeder::class)->run())->toThrow(RuntimeException::class);
    expect(User::count())->toBe(0);

    app()->detectEnvironment(fn () => 'testing');
    app(DevelopmentSeeder::class)->setContainer(app())->run();
    $dev = User::where('email', 'dev@example.test')->firstOrFail();
    expect(Hash::check('password', $dev->password))->toBeFalse();
});

it('bootstraps the first platform admin from secure input', function () {
    $this->seed(DatabaseSeeder::class);

    f12Bootstrap()->assertSuccessful();

    $admin = User::where('email', 'root@hero.test')->firstOrFail();
    expect($admin->hasPermission('platform.identity.manage'))->toBeTrue()
        ->and($admin->hasPermission('platform.companies.provision'))->toBeTrue()
        ->and(Hash::check('Str0ng-Passphrase-1', $admin->password))->toBeTrue()
        ->and($admin->company_id)->toBeNull()
        ->and(AuditLog::where('operation', 'platform.admin.bootstrapped')->count())->toBe(1);
});

it('refuses to bootstrap when the platform-admin role is inactive without creating partial data', function () {
    $this->seed(DatabaseSeeder::class);
    $role = Role::query()->where('code', 'platform-admin')->whereNull('company_id')->firstOrFail();
    $role->update(['status' => 'inactive']);

    f12Bootstrap()->assertFailed();

    expect(User::where('email', 'root@hero.test')->exists())->toBeFalse()
        ->and(User::count())->toBe(0)
        ->and(AuditLog::where('operation', 'platform.admin.bootstrapped')->exists())->toBeFalse();
    $this->assertDatabaseMissing('user_roles', ['role_id' => $role->id]);
});

it('refuses to re-initialize once a platform admin exists', function () {
    $this->seed(DatabaseSeeder::class);
    f12Bootstrap()->assertSuccessful();

    f12Bootstrap('Different-Str0ng-Pass-2', 'second@hero.test')->assertFailed();

    expect(User::where('email', 'second@hero.test')->exists())->toBeFalse()->and(User::count())->toBe(1);
});

it('refuses a weak password and unseeded reference data', function () {
    f12Bootstrap()->assertFailed(); // nothing seeded yet
    expect(User::count())->toBe(0);

    $this->seed(DatabaseSeeder::class);
    f12Bootstrap('short1')->assertFailed();
    expect(User::count())->toBe(0);
});

/* ---------------------------------------------------------------- provisioning */

function f12PlatformAdmin(): User
{
    test()->seed(DatabaseSeeder::class);
    f12Bootstrap()->assertSuccessful();
    $admin = User::where('email', 'root@hero.test')->firstOrFail();
    Sanctum::actingAs($admin, ['*']);

    return $admin;
}

it('lets a platform administrator provision a company with its first administrator atomically', function () {
    f12PlatformAdmin();

    $response = $this->postJson('/api/platform/companies', f12Payload())->assertStatus(201);

    $company = Company::where('code', 'ACME')->firstOrFail();
    $first = User::where('email', 'ada@acme.test')->firstOrFail();
    expect($company->settings)->not->toBeNull()
        ->and($first->company_id)->toBe($company->id)
        ->and($first->phone)->toBe('+15551234567')
        ->and($first->address)->toBe('123 Example Street')
        ->and($first->hasPermission('identity.roles.manage', $company->id))->toBeTrue()
        ->and($first->hasPermission('employees.view', $company->id))->toBeTrue()
        ->and($first->roles()->where('code', config('company_hr_manager_role.code'))->wherePivot('company_id', $company->id)->exists())->toBeTrue()
        ->and(Role::query()
            ->where('company_id', $company->id)
            ->where('code', config('company_hr_manager_role.code'))
            ->exists())->toBeTrue()
        ->and($first->hasPermission('payroll.view', $company->id))->toBeTrue()
        ->and($first->hasPermission('financial_requests.view', $company->id))->toBeTrue()
        ->and($first->hasPermission('platform.identity.manage'))->toBeFalse()
        ->and(Hash::check('Another-Str0ng-Pass', $first->password))->toBeTrue()
        ->and(json_encode($response->json()))->not->toContain('Another-Str0ng-Pass')->and(json_encode($response->json()))->not->toContain('password');
    expect($response->json('data.role.code'))->toBe(config('company_hr_manager_role.code'))
        ->and($response->json('data.first_admin.phone'))->toBe('+15551234567')
        ->and($response->json('data.first_admin.address'))->toBe('123 Example Street');
    expect(AuditLog::where('operation', 'platform.company.provisioned')->count())->toBe(1);
});

it('requires phone and address for the first HR manager account', function () {
    f12PlatformAdmin();

    $this->postJson('/api/platform/companies', f12Payload([
        'admin' => ['phone' => '', 'address' => ''],
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['admin.phone', 'admin.address']);

    expect(Company::where('code', 'ACME')->exists())->toBeFalse()
        ->and(User::where('email', 'ada@acme.test')->exists())->toBeFalse();
});

it('provisioning rolls back completely when any step fails', function () {
    f12PlatformAdmin();
    User::factory()->create(['email' => 'taken@acme.test']);

    $this->postJson('/api/platform/companies', f12Payload(['admin' => ['email' => 'taken@acme.test']]))->assertStatus(422);
    $this->postJson('/api/platform/companies', f12Payload(['company' => ['code' => 'ACME'], 'admin' => ['password' => 'weak']]))->assertStatus(422);

    expect(Company::where('code', 'ACME')->exists())->toBeFalse();
});

it('is idempotent against duplicates: the same company code cannot be provisioned twice', function () {
    f12PlatformAdmin();
    $this->postJson('/api/platform/companies', f12Payload())->assertStatus(201);

    $this->postJson('/api/platform/companies', f12Payload(['admin' => ['email' => 'other@acme.test']]))->assertStatus(422);

    expect(Company::where('code', 'ACME')->count())->toBe(1)->and(User::where('email', 'other@acme.test')->exists())->toBeFalse();
});

it('denies provisioning to company administrators and ordinary users', function () {
    f12PlatformAdmin();
    $this->postJson('/api/platform/companies', f12Payload())->assertStatus(201);
    $companyAdmin = User::where('email', 'ada@acme.test')->firstOrFail();

    Sanctum::actingAs($companyAdmin, ['*']);
    $this->postJson('/api/platform/companies', f12Payload(['company' => ['code' => 'EVIL'], 'admin' => ['email' => 'evil@x.test']]))->assertStatus(403);

    $plain = actingUser();
    $this->postJson('/api/platform/companies', f12Payload(['company' => ['code' => 'EVIL2'], 'admin' => ['email' => 'evil2@x.test']]))->assertStatus(403);
    expect(Company::whereIn('code', ['EVIL', 'EVIL2'])->exists())->toBeFalse();
});

it('requires the company provisioning permission independently of platform identity management', function () {
    test()->seed(DatabaseSeeder::class);
    $identityAdmin = actingUser();
    $identityAdmin->forceFill(['company_id' => null])->save();
    grantPermission($identityAdmin, 'platform.identity.manage');

    $this->postJson('/api/platform/companies', f12Payload([
        'company' => ['code' => 'IDENTITY-ONLY'],
        'admin' => ['email' => 'identity-only@acme.test'],
    ]))->assertForbidden();

    $companyProvisioner = User::factory()->create(['company_id' => null]);
    grantPermission($companyProvisioner, 'platform.companies.provision');
    Sanctum::actingAs($companyProvisioner, ['*']);
    $this->postJson('/api/platform/companies', f12Payload([
        'company' => ['code' => 'PROVISION-ONLY'],
        'admin' => ['email' => 'provision-only@acme.test'],
    ]))->assertCreated()
        ->assertJsonPath('data.company.code', 'PROVISION-ONLY');
});

it('has no public company-creation route', function () {
    $this->postJson('/api/companies', ['name' => 'X', 'code' => 'X'])->assertStatus(401);
    $this->postJson('/api/platform/companies', f12Payload())->assertStatus(401);
});
