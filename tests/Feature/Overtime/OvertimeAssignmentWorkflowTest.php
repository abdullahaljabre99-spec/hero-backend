<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Models\OvertimeAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function createOvertimeAssignmentPayload(array $overrides = []): array
{
    return array_merge([
        'date' => now()->addDays(3)->toDateString(),
        'task' => 'Server migration support',
        'reason' => 'Critical maintenance window',
        'start_time' => '19:00',
        'end_time' => '22:00',
        'notes' => null,
    ], $overrides);
}

test('a manager can create and submit an overtime assignment for HR review', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->for($company)->create();

    $response = $this->postJson(
        "/api/companies/{$company->id}/overtime-assignments",
        createOvertimeAssignmentPayload(['employee_id' => $employee->id])
    );

    $response->assertStatus(201)
        ->assertJsonPath('data.status', 'pending_hr')
        ->assertJsonPath('data.expected_minutes', 180);

    $this->assertDatabaseHas('overtime_assignments', [
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'pending_hr',
        'expected_minutes' => 180,
    ]);
});

test('creating with submit=false leaves the assignment as a draft', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->for($company)->create();

    $response = $this->postJson(
        "/api/companies/{$company->id}/overtime-assignments",
        createOvertimeAssignmentPayload(['employee_id' => $employee->id, 'submit' => false])
    );

    $response->assertStatus(201)->assertJsonPath('data.status', 'draft');
});

test('an end time before the start time is rejected', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->for($company)->create();

    $response = $this->postJson(
        "/api/companies/{$company->id}/overtime-assignments",
        createOvertimeAssignmentPayload(['employee_id' => $employee->id, 'start_time' => '09:00', 'end_time' => '09:00'])
    );

    $response->assertStatus(422)->assertJsonPath('error', 'invalid_overtime_time_range');
});

test('HR can approve a pending assignment', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'pending_hr',
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/approve");

    $response->assertStatus(200)->assertJsonPath('data.status', 'approved');
});

test('HR rejecting an assignment requires a reason', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'pending_hr',
    ]);

    $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/reject", [])
        ->assertStatus(422);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/reject", [
        'decision_reason' => 'No budget for this overtime.',
    ]);

    $response->assertStatus(200)->assertJsonPath('data.status', 'rejected');
});

test('HR can return an assignment to the manager, who can resubmit it', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'pending_hr',
    ]);

    $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/return", [
        'decision_reason' => 'Please add more detail to the task description.',
    ])->assertStatus(200)->assertJsonPath('data.status', 'returned');

    $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/submit")
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'pending_hr');
});

test('approving an already-approved assignment is an invalid transition', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/approve");

    $response->assertStatus(409)->assertJsonPath('error', 'invalid_overtime_transition');
});

test('a rejected assignment cannot be cancelled (terminal state)', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->rejected()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/cancel");

    $response->assertStatus(409);
});

test('a manager or HR can cancel a pending assignment', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, OVERTIME_PERMS);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'pending_hr',
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/cancel", [
        'cancellation_reason' => 'Task cancelled upstream.',
    ]);

    $response->assertStatus(200)->assertJsonPath('data.status', 'cancelled');
});

test('the assigned employee cannot approve their own overtime assignment', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);
    Sanctum::actingAs($user, ['*']);

    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'status' => 'pending_hr',
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/approve");

    $response->assertStatus(403);
});
