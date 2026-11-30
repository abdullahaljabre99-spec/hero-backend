<?php

use App\Domain\Company\Context\CompanyContext;
use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a branch belonging to another company is not reachable through a foreign company route', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, ORG_PERMS);
    $companyB = Company::factory()->create();
    $branchOfB = Branch::factory()->for($companyB)->create();

    // Scoped route-model binding must 404 this, since $branchOfB does not
    // belong to $companyA — this is the routing-layer tenant isolation
    // check (Route::apiResource('companies.branches', ...)->scoped()).
    $this->getJson("/api/companies/{$companyA->id}/branches/{$branchOfB->id}")
        ->assertStatus(404);
});

test('listing branches under a company never returns another companys branches', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, ORG_PERMS);
    $companyB = Company::factory()->create();
    Branch::factory()->for($companyA)->count(2)->create();
    Branch::factory()->for($companyB)->count(3)->create();

    $response = $this->getJson("/api/companies/{$companyA->id}/branches");

    $response->assertStatus(200);
    $response->assertJsonCount(2, 'data');
});

test('the CompanyScope global scope filters queries once a CompanyContext is bound', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    Branch::factory()->for($companyA)->create();
    Branch::factory()->for($companyB)->create();

    app()->instance(
        CompanyContext::class,
        CompanyContext::forCompany($companyA->id)
    );

    expect(Branch::query()->count())->toBe(1);
    expect(Branch::query()->first()->company_id)->toBe($companyA->id);
});

test('without a bound CompanyContext, no automatic filtering is applied', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    Branch::factory()->for($companyA)->create();
    Branch::factory()->for($companyB)->create();

    expect(Branch::query()->count())->toBe(2);
});

test('deleting a branch cannot be performed through a mismatched company route', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, ORG_PERMS);
    $companyB = Company::factory()->create();
    $branchOfB = Branch::factory()->for($companyB)->create();

    $this->deleteJson("/api/companies/{$companyA->id}/branches/{$branchOfB->id}")
        ->assertStatus(404);

    $this->assertDatabaseHas('branches', ['id' => $branchOfB->id]);
});
