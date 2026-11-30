<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an employee can be created under a company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);

    $response = $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-001',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'identity_number' => 'ID-1001',
        'father_name' => 'Byron',
        'mother_name' => 'Annabella',
        'phone_number' => '+44123456789',
    ]);

    $response->assertStatus(201);
    $this->assertDatabaseHas('employees', [
        'company_id' => $company->id,
        'employee_number' => 'EMP-001',
        'status' => 'active',
        'identity_number' => 'ID-1001',
        'father_name' => 'Byron',
        'mother_name' => 'Annabella',
        'phone_number' => '+44123456789',
    ]);
});

test('an employee salary and currency are saved during creation', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, [...EMPLOYEE_PERMS, 'employees.pay.manage']);

    $response = $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-002',
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'current_salary' => '1250.50',
        'salary_currency' => 'SYP',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.current_salary', '1250.50')
        ->assertJsonPath('data.salary_currency', 'SYP');
    $this->assertDatabaseHas('employees', [
        'company_id' => $company->id,
        'employee_number' => 'EMP-002',
        'current_salary' => '1250.50',
        'salary_currency' => 'SYP',
    ]);
});

test('an employee salary cannot be created without its currency', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, [...EMPLOYEE_PERMS, 'employees.pay.manage']);

    $response = $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-003',
        'first_name' => 'Katherine',
        'last_name' => 'Johnson',
        'current_salary' => '1250.50',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['salary_currency']);
    $this->assertDatabaseMissing('employees', [
        'company_id' => $company->id,
        'employee_number' => 'EMP-003',
    ]);
});

test('an employee salary currency cannot be created without its salary', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, [...EMPLOYEE_PERMS, 'employees.pay.manage']);

    $response = $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-004',
        'first_name' => 'Dorothy',
        'last_name' => 'Vaughan',
        'salary_currency' => 'USD',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['current_salary']);
    $this->assertDatabaseMissing('employees', [
        'company_id' => $company->id,
        'employee_number' => 'EMP-004',
    ]);
});

test('employee_number must be unique per company but may repeat across companies', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    Employee::factory()->for($companyA)->create(['employee_number' => 'EMP-001']);

    // Same number, different company -> allowed.
    // The actor is a member of one company at a time: act inside B for B's request.
    joinCompanyWith($actor, $companyB, EMPLOYEE_PERMS);
    $this->postJson("/api/companies/{$companyB->id}/employees", [
        'employee_number' => 'EMP-001',
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
    ])->assertStatus(201);

    // Same number, same company -> rejected.
    joinCompanyWith($actor, $companyA, EMPLOYEE_PERMS);
    $this->postJson("/api/companies/{$companyA->id}/employees", [
        'employee_number' => 'EMP-001',
        'first_name' => 'Duplicate',
        'last_name' => 'Person',
    ])->assertStatus(422)->assertJsonValidationErrors(['employee_number']);
});

test('required fields are enforced on creation', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);

    $this->postJson("/api/companies/{$company->id}/employees", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['employee_number', 'first_name', 'last_name']);
});

test('an invalid status is rejected', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);

    $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-001',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'status' => 'not_a_real_status',
    ])->assertStatus(422)->assertJsonValidationErrors(['status']);
});

test('a valid organizational assignment is accepted', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $branch = Branch::factory()->for($company)->create();
    $department = Department::factory()->for($company)->create(['branch_id' => $branch->id]);
    $section = Section::factory()->for($company)->create(['department_id' => $department->id]);
    $unit = Unit::factory()->for($company)->create(['section_id' => $section->id]);
    $job = Job::factory()->for($company)->create(['unit_id' => $unit->id]);

    $response = $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-001',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'branch_id' => $branch->id,
        'department_id' => $department->id,
        'section_id' => $section->id,
        'unit_id' => $unit->id,
        'job_id' => $job->id,
    ]);

    $response->assertStatus(201);
    $this->assertDatabaseHas('employees', [
        'employee_number' => 'EMP-001',
        'branch_id' => $branch->id,
        'job_id' => $job->id,
    ]);
});

test('an organizational assignment from a different company is rejected', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $otherCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->for($otherCompany)->create();

    $response = $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-001',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'branch_id' => $foreignBranch->id,
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors(['branch_id']);
});

test('a manager assignment from a different company is rejected', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $otherCompany = Company::factory()->create();
    $foreignManager = Employee::factory()->for($otherCompany)->create();

    $response = $this->postJson("/api/companies/{$company->id}/employees", [
        'employee_number' => 'EMP-001',
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'manager_id' => $foreignManager->id,
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors(['manager_id']);
});

test('employees can be listed, updated, and support a same-company manager', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $manager = Employee::factory()->for($company)->create();
    $employee = Employee::factory()->for($company)->create(['manager_id' => $manager->id]);

    $this->getJson("/api/companies/{$company->id}/employees")->assertStatus(200);

    $this->patchJson("/api/companies/{$company->id}/employees/{$employee->id}", [
        'status' => 'inactive',
    ])->assertStatus(200)->assertJsonPath('data.status', 'inactive');

    $this->getJson("/api/companies/{$company->id}/employees/{$employee->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.manager_id', $manager->id);
});

test('employee personal details are only included in individual detail responses', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $employee = Employee::factory()->for($company)->create([
        'identity_number' => 'ID-2002',
        'father_name' => 'Father',
        'mother_name' => 'Mother',
        'phone_number' => '+10000000000',
    ]);

    $this->getJson("/api/companies/{$company->id}/employees/{$employee->id}")
        ->assertOk()
        ->assertJsonPath('data.identity_number', 'ID-2002')
        ->assertJsonPath('data.father_name', 'Father')
        ->assertJsonPath('data.mother_name', 'Mother')
        ->assertJsonPath('data.phone_number', '+10000000000');

    $this->getJson("/api/companies/{$company->id}/employees")
        ->assertOk()
        ->assertJsonMissingPath('data.0.identity_number')
        ->assertJsonMissingPath('data.0.father_name')
        ->assertJsonMissingPath('data.0.mother_name')
        ->assertJsonMissingPath('data.0.phone_number');
});

test('employee personal details can be updated', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $employee = Employee::factory()->for($company)->create();

    $this->patchJson("/api/companies/{$company->id}/employees/{$employee->id}", [
        'identity_number' => 'ID-3003',
        'father_name' => 'Updated father',
        'mother_name' => 'Updated mother',
        'phone_number' => '555-1234',
    ])->assertOk()
        ->assertJsonPath('data.identity_number', 'ID-3003')
        ->assertJsonPath('data.father_name', 'Updated father')
        ->assertJsonPath('data.mother_name', 'Updated mother')
        ->assertJsonPath('data.phone_number', '555-1234');
});

test('the update endpoint does not accept organizational fields', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $branch = Branch::factory()->for($company)->create();
    $employee = Employee::factory()->for($company)->create();

    $this->patchJson("/api/companies/{$company->id}/employees/{$employee->id}", [
        'branch_id' => $branch->id,
    ])->assertStatus(200);

    // branch_id silently ignored (not in UpdateEmployeeRequest's rules,
    // so Form Request validated() never contains it) — current
    // organization must only change via the transfer endpoint.
    expect($employee->fresh()->branch_id)->toBeNull();
});

test('no destroy endpoint exists for employees', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, EMPLOYEE_PERMS);
    $employee = Employee::factory()->for($company)->create();

    $this->deleteJson("/api/companies/{$company->id}/employees/{$employee->id}")
        ->assertStatus(405);
});
