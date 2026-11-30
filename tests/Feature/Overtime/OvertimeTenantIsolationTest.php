<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Overtime\Models\OvertimeRule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('forCompany scoping never returns another company\'s overtime assignment', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $employeeA = Employee::factory()->create(['company_id' => $companyA->id]);
    $employeeB = Employee::factory()->create(['company_id' => $companyB->id]);

    OvertimeAssignment::factory()->create(['company_id' => $companyA->id, 'employee_id' => $employeeA->id]);
    $assignmentB = OvertimeAssignment::factory()->create(['company_id' => $companyB->id, 'employee_id' => $employeeB->id]);

    expect(OvertimeAssignment::forCompany($companyA->id)->count())->toBe(1);
    expect(OvertimeAssignment::forCompany($companyA->id)->find($assignmentB->id))->toBeNull();
});

test('a request scoped to company A cannot view or act on company B\'s overtime assignment via the API', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, OVERTIME_PERMS);
    $companyB = Company::factory()->create();
    $employeeB = Employee::factory()->create(['company_id' => $companyB->id]);

    $assignmentB = OvertimeAssignment::factory()->create([
        'company_id' => $companyB->id,
        'employee_id' => $employeeB->id,
        'status' => 'pending_hr',
    ]);

    $this->getJson("/api/companies/{$companyA->id}/overtime-assignments/{$assignmentB->id}")
        ->assertStatus(404);

    $this->postJson("/api/companies/{$companyA->id}/overtime-assignments/{$assignmentB->id}/approve")
        ->assertStatus(404);
});

test('an overtime result cannot be accessed or hours-approved through the wrong company', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, OVERTIME_PERMS);
    $companyB = Company::factory()->create();
    $employeeB = Employee::factory()->create(['company_id' => $companyB->id]);
    $assignmentB = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $companyB->id,
        'employee_id' => $employeeB->id,
    ]);
    $resultB = OvertimeResult::factory()->pendingHoursApproval()->create([
        'company_id' => $companyB->id,
        'employee_id' => $employeeB->id,
        'overtime_assignment_id' => $assignmentB->id,
    ]);

    $this->getJson("/api/companies/{$companyA->id}/overtime-results/{$resultB->id}")
        ->assertStatus(404);

    $this->postJson("/api/companies/{$companyA->id}/overtime-results/{$resultB->id}/approve-hours")
        ->assertStatus(404);
});

test('each company has its own independent overtime rule row', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $ruleA = OvertimeRule::factory()->create(['company_id' => $companyA->id, 'minimum_overtime_minutes' => 15]);
    $ruleB = OvertimeRule::factory()->create(['company_id' => $companyB->id, 'minimum_overtime_minutes' => 45]);

    expect(OvertimeRule::forCompany($companyA->id)->first()->minimum_overtime_minutes)->toBe(15);
    expect(OvertimeRule::forCompany($companyB->id)->first()->minimum_overtime_minutes)->toBe(45);
    expect($ruleA->id)->not->toBe($ruleB->id);
});

test('the overtime rule endpoint for company A never exposes company B\'s configuration', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompanyWith($actor, $companyA, OVERTIME_PERMS);
    $companyB = Company::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $companyB->id, 'minimum_overtime_minutes' => 999]);

    $response = $this->getJson("/api/companies/{$companyA->id}/overtime-rule");

    $response->assertStatus(200);
    expect($response->json('data.minimum_overtime_minutes'))->not->toBe(999);
});
