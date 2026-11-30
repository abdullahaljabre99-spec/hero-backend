<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('an employee supports a self-referential manager relationship', function () {
    $company = Company::factory()->create();
    $manager = Employee::factory()->for($company)->create();
    $report = Employee::factory()->for($company)->create(['manager_id' => $manager->id]);

    expect($report->manager->id)->toBe($manager->id)
        ->and($manager->subordinates)->toHaveCount(1)
        ->and($manager->subordinates->first()->id)->toBe($report->id);
});

test('a manager_id belonging to a different company is rejected at the database level', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $foreignManager = Employee::factory()->for($companyB)->create();

    Employee::factory()->for($companyA)->create(['manager_id' => $foreignManager->id]);
})->throws(QueryException::class);

test('an employee is not required to have a linked user account', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();

    expect($employee->user)->toBeNull();
});

test('a user is not required to be linked to an employee', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);

    expect($user->employee_id)->toBeNull();
});

test('an employee resolves its linked user account when employee_id is set', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();
    $user = User::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);

    expect($employee->fresh()->user->id)->toBe($user->id);
});

test('linking a user to an employee from a different company is rejected at the database level', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $employeeOfB = Employee::factory()->for($companyB)->create();

    User::factory()->create(['company_id' => $companyA->id, 'employee_id' => $employeeOfB->id]);
})->throws(QueryException::class);
