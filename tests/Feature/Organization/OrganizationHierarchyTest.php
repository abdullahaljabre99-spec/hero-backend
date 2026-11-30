<?php

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a branch can be created under a company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);

    $response = $this->postJson("/api/companies/{$company->id}/branches", [
        'name' => 'Head Office',
        'code' => 'HQ',
    ]);

    $response->assertStatus(201);
    $this->assertDatabaseHas('branches', ['company_id' => $company->id, 'code' => 'HQ']);
});

test('branch code must be unique per company but may repeat across companies', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    Branch::factory()->for($companyA)->create(['code' => 'HQ']);

    // Same code, different company -> allowed.
    // The actor is a member of one company at a time: act inside B for B's request.
    joinCompanyWith($actor, $companyB, ORG_PERMS);
    $this->postJson("/api/companies/{$companyB->id}/branches", [
        'name' => 'Head Office',
        'code' => 'HQ',
    ])->assertStatus(201);

    // Same code, same company -> rejected.
    joinCompanyWith($actor, $companyA, ORG_PERMS);
    $this->postJson("/api/companies/{$companyA->id}/branches", [
        'name' => 'Duplicate',
        'code' => 'HQ',
    ])->assertStatus(422);
});

test('a department can optionally belong to a branch in the same company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);
    $branch = Branch::factory()->for($company)->create();

    $response = $this->postJson("/api/companies/{$company->id}/departments", [
        'name' => 'Engineering',
        'code' => 'ENG',
        'branch_id' => $branch->id,
    ]);

    $response->assertStatus(201);
    $this->assertDatabaseHas('departments', ['code' => 'ENG', 'branch_id' => $branch->id]);
});

test('a department cannot reference a branch from a different company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);
    $otherCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->for($otherCompany)->create();

    $response = $this->postJson("/api/companies/{$company->id}/departments", [
        'name' => 'Engineering',
        'code' => 'ENG',
        'branch_id' => $foreignBranch->id,
    ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['branch_id']);
});

test('a section requires a department in the same company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);
    $department = Department::factory()->for($company)->create();

    $this->postJson("/api/companies/{$company->id}/sections", [
        'name' => 'Backend',
        'code' => 'BE',
        'department_id' => $department->id,
    ])->assertStatus(201);

    $otherCompany = Company::factory()->create();
    $foreignDepartment = Department::factory()->for($otherCompany)->create();

    $this->postJson("/api/companies/{$company->id}/sections", [
        'name' => 'Backend 2',
        'code' => 'BE2',
        'department_id' => $foreignDepartment->id,
    ])->assertStatus(422);
});

test('a unit requires a section in the same company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);
    $department = Department::factory()->for($company)->create();
    $section = Section::factory()->for($company)->create(['department_id' => $department->id]);

    $this->postJson("/api/companies/{$company->id}/units", [
        'name' => 'Platform',
        'code' => 'PLT',
        'section_id' => $section->id,
    ])->assertStatus(201);
});

test('a job can optionally belong to a unit in the same company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);
    $department = Department::factory()->for($company)->create();
    $section = Section::factory()->for($company)->create(['department_id' => $department->id]);
    $unit = Unit::factory()->for($company)->create(['section_id' => $section->id]);

    $response = $this->postJson("/api/companies/{$company->id}/jobs", [
        'title' => 'Senior Backend Engineer',
        'code' => 'SBE',
        'unit_id' => $unit->id,
    ]);

    $response->assertStatus(201);
    $this->assertDatabaseHas('job_titles', ['code' => 'SBE', 'unit_id' => $unit->id]);
});

test('a job can be created without any unit', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);

    $this->postJson("/api/companies/{$company->id}/jobs", [
        'title' => 'General Consultant',
        'code' => 'GC',
    ])->assertStatus(201);
});

test('organization resources can be listed, updated and deleted', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ORG_PERMS);
    $branch = Branch::factory()->for($company)->create();

    $this->getJson("/api/companies/{$company->id}/branches")->assertStatus(200);

    $this->patchJson("/api/companies/{$company->id}/branches/{$branch->id}", [
        'status' => 'inactive',
    ])->assertStatus(200)->assertJsonPath('data.status', 'inactive');

    $this->deleteJson("/api/companies/{$company->id}/branches/{$branch->id}")
        ->assertStatus(204);

    $this->assertDatabaseMissing('branches', ['id' => $branch->id]);
});
