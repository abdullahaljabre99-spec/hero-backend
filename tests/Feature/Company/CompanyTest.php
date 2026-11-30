<?php

use App\Application\Actions\Company\CreateCompanyAction;
use App\Domain\Company\Models\Company;
use App\Http\Requests\Company\StoreCompanyRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;

uses(RefreshDatabase::class);

// Phase 16: POST /api/companies fails closed (no documented authorization for tenant provisioning),
// so the creation behaviour is exercised through CreateCompanyAction, the code path provisioning uses.
test('a company can be created with a default settings record', function () {
    $company = app(CreateCompanyAction::class)->execute([
        'name' => 'Acme Corp',
        'code' => 'ACME',
    ]);

    expect($company->code)->toBe('ACME');
    $this->assertDatabaseHas('companies', ['code' => 'ACME']);
    $this->assertDatabaseHas('company_settings', ['company_id' => $company->id, 'default_currency' => 'USD']);
});

test('company code must be globally unique', function () {
    Company::factory()->create(['code' => 'DUP']);

    $validator = Validator::make(
        ['name' => 'Another Co', 'code' => 'DUP'],
        (new StoreCompanyRequest)->rules(),
    );

    expect($validator->fails())->toBeTrue()->and($validator->errors()->keys())->toContain('code');
});

test('creating a company over the API is refused for everyone until its authorization is decided', function () {
    $user = actingUser();
    $this->postJson('/api/companies', ['name' => 'Acme Corp', 'code' => 'ACME'])->assertStatus(403);

    grantPermission($user, 'platform.identity.manage'); // a platform user is not enough either
    $this->postJson('/api/companies', ['name' => 'Acme Corp', 'code' => 'ACME'])->assertStatus(403);

    $this->assertDatabaseMissing('companies', ['code' => 'ACME']);
});

test('a company user sees and changes only their own company; platform authorization reaches any', function () {
    $mine = Company::factory()->create();
    $other = Company::factory()->create();
    $user = joinCompany(actingUser(), $mine);

    expect(collect($this->getJson('/api/companies')->assertOk()->json('data'))->pluck('id')->all())->toBe([$mine->id]);
    $this->getJson("/api/companies/{$other->id}")->assertStatus(403);
    $this->patchJson("/api/companies/{$other->id}", ['status' => 'inactive'])->assertStatus(403);
    expect($other->fresh()->status)->not->toBe('inactive');

    grantPermission($user, 'platform.identity.manage');
    $this->getJson("/api/companies/{$other->id}")->assertOk();
    expect(count($this->getJson('/api/companies')->json('data')))->toBe(2);
});

test('a company can be listed and shown', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);

    $this->getJson('/api/companies')->assertStatus(200);
    $this->getJson("/api/companies/{$company->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $company->id);
});

test('a company can be updated by a member holding company.manage', function () {
    $actor = actingUser();
    $company = Company::factory()->create(['status' => 'active']);
    joinCompanyWith($actor, $company, ['company.manage']);

    $this->patchJson("/api/companies/{$company->id}", ['name' => 'Renamed Co'])
        ->assertStatus(200)
        ->assertJsonPath('data.name', 'Renamed Co');
    $this->getJson("/api/companies/{$company->id}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Renamed Co');
});

test('a plain company member cannot update the company profile (F-05)', function () {
    $actor = actingUser();
    $company = Company::factory()->create(['name' => 'Original']);
    joinCompany($actor, $company);

    $this->patchJson("/api/companies/{$company->id}", ['name' => 'Hijacked'])->assertStatus(403);

    expect($company->fresh()->name)->toBe('Original');
});

test('company.manage alone cannot activate or deactivate the tenant (platform-only)', function () {
    $actor = actingUser();
    $company = Company::factory()->create(['status' => 'active']);
    joinCompanyWith($actor, $company, ['company.manage']);

    $this->patchJson("/api/companies/{$company->id}", ['status' => 'inactive'])->assertStatus(403);

    expect($company->fresh()->status)->toBe('active');
});

test('a platform administrator can change a company status', function () {
    $actor = actingUser();
    $company = Company::factory()->create(['status' => 'active']);
    joinCompany($actor, $company);
    grantPlatformAdmin($actor);

    $this->patchJson("/api/companies/{$company->id}", ['status' => 'inactive'])
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'inactive');
});

test('a member of another company cannot update this company', function () {
    $actor = actingUser();
    $mine = Company::factory()->create();
    $other = Company::factory()->create(['name' => 'Other']);
    joinCompanyWith($actor, $mine, ['company.manage']);

    $this->patchJson("/api/companies/{$other->id}", ['name' => 'Nope'])->assertStatus(403);

    expect($other->fresh()->name)->toBe('Other');
});

test('unauthenticated requests cannot access company endpoints', function () {
    $company = Company::factory()->create();

    $this->getJson('/api/companies')->assertStatus(401);
    $this->getJson("/api/companies/{$company->id}")->assertStatus(401);
});
