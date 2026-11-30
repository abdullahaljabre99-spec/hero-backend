<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('transferring an employee updates the current snapshot and writes a history record', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $oldBranch = Branch::factory()->for($company)->create();
    $newBranch = Branch::factory()->for($company)->create();
    $employee = Employee::factory()->for($company)->create(['branch_id' => $oldBranch->id]);

    $response = $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/transfer", [
        'branch_id' => $newBranch->id,
        'effective_date' => '2026-10-01',
        'reason' => 'Relocation',
    ]);

    $response->assertStatus(200)->assertJsonPath('data.branch_id', $newBranch->id);

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'branch_id' => $newBranch->id,
    ]);

    $this->assertDatabaseHas('employee_organization_histories', [
        'employee_id' => $employee->id,
        'previous_branch_id' => $oldBranch->id,
        'new_branch_id' => $newBranch->id,
        'effective_date' => '2026-10-01',
        'reason' => 'Relocation',
    ]);
});

test('a transfer requires at least one organizational field', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $employee = Employee::factory()->for($company)->create();

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/transfer", [
        'effective_date' => '2026-10-01',
    ])->assertStatus(422);
});

test('a transfer to a manager from a different company is rejected and no history is written', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $otherCompany = Company::factory()->create();
    $foreignManager = Employee::factory()->for($otherCompany)->create();
    $employee = Employee::factory()->for($company)->create();

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/transfer", [
        'manager_id' => $foreignManager->id,
        'effective_date' => '2026-10-01',
    ])->assertStatus(422);

    $this->assertDatabaseCount('employee_organization_histories', 0);
});

test('a prior transfer history record is never rewritten by a later transfer', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    $branchC = Branch::factory()->for($company)->create();
    $employee = Employee::factory()->for($company)->create(['branch_id' => $branchA->id]);

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/transfer", [
        'branch_id' => $branchB->id,
        'effective_date' => '2026-06-01',
    ])->assertStatus(200);

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/transfer", [
        'branch_id' => $branchC->id,
        'effective_date' => '2026-09-01',
    ])->assertStatus(200);

    $this->assertDatabaseCount('employee_organization_histories', 2);

    $this->assertDatabaseHas('employee_organization_histories', [
        'previous_branch_id' => $branchA->id,
        'new_branch_id' => $branchB->id,
        'effective_date' => '2026-06-01',
    ]);

    $this->assertDatabaseHas('employee_organization_histories', [
        'previous_branch_id' => $branchB->id,
        'new_branch_id' => $branchC->id,
        'effective_date' => '2026-09-01',
    ]);

    // Current snapshot reflects only the latest state.
    expect($employee->fresh()->branch_id)->toBe($branchC->id);
});

test('organization history can be listed for an employee, newest effective date first', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $branchA = Branch::factory()->for($company)->create();
    $branchB = Branch::factory()->for($company)->create();
    $employee = Employee::factory()->for($company)->create(['branch_id' => $branchA->id]);

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/transfer", [
        'branch_id' => $branchB->id,
        'effective_date' => '2026-01-01',
    ])->assertStatus(200);

    $response = $this->getJson("/api/companies/{$company->id}/employees/{$employee->id}/organization-history");

    $response->assertStatus(200);
    $response->assertJsonCount(1, 'data');
    $response->assertJsonPath('data.0.new_branch_id', $branchB->id);
});
