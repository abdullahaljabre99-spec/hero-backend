<?php

use App\Domain\Company\Context\CompanyContext;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an employee belonging to another company is not reachable through a foreign company route', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, EMPLOYEE_PERMS);
    $companyB = Company::factory()->create();
    $employeeOfB = Employee::factory()->for($companyB)->create();

    $this->getJson("/api/companies/{$companyA->id}/employees/{$employeeOfB->id}")
        ->assertStatus(404);
});

test('listing employees under a company never returns another companys employees', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, EMPLOYEE_PERMS);
    $companyB = Company::factory()->create();
    Employee::factory()->for($companyA)->count(2)->create();
    Employee::factory()->for($companyB)->count(3)->create();

    $response = $this->getJson("/api/companies/{$companyA->id}/employees");

    $response->assertStatus(200);
    $response->assertJsonCount(2, 'data');
});

test('the CompanyScope global scope filters Employee queries once a CompanyContext is bound', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    Employee::factory()->for($companyA)->create();
    Employee::factory()->for($companyB)->create();

    app()->instance(
        CompanyContext::class,
        CompanyContext::forCompany($companyA->id)
    );

    expect(Employee::query()->count())->toBe(1);
    expect(Employee::query()->first()->company_id)->toBe($companyA->id);
});

test('updating an employee cannot be performed through a mismatched company route', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, EMPLOYEE_PERMS);
    $companyB = Company::factory()->create();
    $employeeOfB = Employee::factory()->for($companyB)->create();

    $this->patchJson("/api/companies/{$companyA->id}/employees/{$employeeOfB->id}", [
        'first_name' => 'Changed',
    ])->assertStatus(404);

    $this->assertDatabaseMissing('employees', ['id' => $employeeOfB->id, 'first_name' => 'Changed']);
});

test('transferring an employee cannot be performed through a mismatched company route', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, EMPLOYEE_PERMS);
    $companyB = Company::factory()->create();
    $employeeOfB = Employee::factory()->for($companyB)->create();

    $this->postJson("/api/companies/{$companyA->id}/employees/{$employeeOfB->id}/transfer", [
        'effective_date' => now()->toDateString(),
        'reason' => 'test',
    ])->assertStatus(404);
});
