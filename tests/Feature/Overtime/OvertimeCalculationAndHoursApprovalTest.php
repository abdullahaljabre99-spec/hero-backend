<?php

use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Overtime\Models\OvertimeRule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Creates an approved OvertimeAssignment plus its OvertimeResult (in the
 * given state) for the SAME company/employee, since overtime_results has
 * a composite FK to overtime_assignments on (id, company_id) that sqlite
 * enforces in this test suite (config/database.php
 * foreign_key_constraints => true).
 */
function createOvertimeResultFixture(Company $company, Employee $employee, string $state, array $overrides = []): OvertimeResult
{
    $assignment = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
    ]);

    return OvertimeResult::factory()->{$state}()->create(array_merge([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'overtime_assignment_id' => $assignment->id,
    ], $overrides));
}

test('actual overtime cannot be calculated until the assignment is HR-approved', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'pending_hr',
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/calculate");

    $response->assertStatus(422)->assertJsonPath('error', 'overtime_assignment_not_approved');
});

test('calculating with no attendance evidence produces insufficient_evidence', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-10',
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/calculate");

    $response->assertStatus(200)->assertJsonPath('data.status', 'insufficient_evidence');
    expect($response->json('data.actual_minutes'))->toBeNull();
});

test('calculating with sufficient attendance evidence produces a pending_hours_approval result using overtime_candidate_minutes', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-10',
    ]);

    AttendanceDailyResult::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-10',
        'first_in' => '2026-02-10 09:00:00',
        'first_out' => '2026-02-10 20:00:00',
        'overtime_candidate_minutes' => 90,
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/calculate");

    $response->assertStatus(200)
        ->assertJsonPath('data.status', 'pending_hours_approval')
        ->assertJsonPath('data.actual_minutes', 90)
        ->assertJsonPath('data.calculation_version', 1);

    $this->assertDatabaseCount('overtime_results', 1);
});

test('recalculating overwrites the same result row and bumps calculation_version rather than duplicating', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-10',
    ]);

    $daily = AttendanceDailyResult::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-10',
        'first_in' => '2026-02-10 09:00:00',
        'overtime_candidate_minutes' => 40,
    ]);

    $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/calculate")
        ->assertStatus(200)->assertJsonPath('data.calculation_version', 1);

    $daily->update(['overtime_candidate_minutes' => 75]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/calculate");

    $response->assertStatus(200)
        ->assertJsonPath('data.calculation_version', 2)
        ->assertJsonPath('data.actual_minutes', 75);

    $this->assertDatabaseCount('overtime_results', 1);
});

test('observed overtime below the configured minimum is insufficient_evidence', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    OvertimeRule::factory()->create(['company_id' => $company->id, 'minimum_overtime_minutes' => 60]);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-10',
    ]);

    AttendanceDailyResult::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-10',
        'first_in' => '2026-02-10 09:00:00',
        'overtime_candidate_minutes' => 20,
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/calculate");

    $response->assertStatus(200)->assertJsonPath('data.status', 'insufficient_evidence');
});

test('hours approval defaults to the rounded/capped suggestion when no override is supplied', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    OvertimeRule::factory()->create([
        'company_id' => $company->id,
        'minimum_overtime_minutes' => 30,
        'maximum_overtime_minutes_per_assignment' => 120,
        'rounding_increment_minutes' => 15,
        'rounding_method' => 'nearest',
    ]);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $result = createOvertimeResultFixture($company, $employee, 'pendingHoursApproval', ['actual_minutes' => 92]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-results/{$result->id}/approve-hours");

    $response->assertStatus(200)
        ->assertJsonPath('data.status', 'approved_for_payroll')
        ->assertJsonPath('data.approved_minutes', 90); // rounds to nearest 15
});

test('hours approval accepts an explicit override within the maximum', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    OvertimeRule::factory()->create(['company_id' => $company->id, 'maximum_overtime_minutes_per_assignment' => 120]);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $result = createOvertimeResultFixture($company, $employee, 'pendingHoursApproval', ['actual_minutes' => 100]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-results/{$result->id}/approve-hours", [
        'approved_minutes' => 60,
    ]);

    $response->assertStatus(200)->assertJsonPath('data.approved_minutes', 60);
});

test('hours approval rejects an override that exceeds the configured maximum', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    OvertimeRule::factory()->create(['company_id' => $company->id, 'maximum_overtime_minutes_per_assignment' => 120]);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $result = createOvertimeResultFixture($company, $employee, 'pendingHoursApproval', ['actual_minutes' => 100]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-results/{$result->id}/approve-hours", [
        'approved_minutes' => 200,
    ]);

    $response->assertStatus(422)->assertJsonPath('error', 'overtime_exceeds_maximum_minutes');
});

test('hours can be rejected with a required reason, and a rejected result is terminal', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $result = createOvertimeResultFixture($company, $employee, 'pendingHoursApproval');

    $this->postJson("/api/companies/{$company->id}/overtime-results/{$result->id}/reject-hours", [])
        ->assertStatus(422);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-results/{$result->id}/reject-hours", [
        'rejection_reason' => 'Hours could not be verified against the timesheet.',
    ]);

    $response->assertStatus(200)->assertJsonPath('data.status', 'rejected');

    $second = $this->postJson("/api/companies/{$company->id}/overtime-results/{$result->id}/approve-hours");
    $second->assertStatus(409)->assertJsonPath('error', 'invalid_overtime_transition');
});

test('an insufficient_evidence result cannot go straight to hours approval', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $result = createOvertimeResultFixture($company, $employee, 'insufficientEvidence');

    $response = $this->postJson("/api/companies/{$company->id}/overtime-results/{$result->id}/approve-hours");

    $response->assertStatus(409)->assertJsonPath('error', 'invalid_overtime_transition');
});
