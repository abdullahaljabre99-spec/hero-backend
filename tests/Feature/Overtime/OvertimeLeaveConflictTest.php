<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveConflict;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Overtime\Models\OvertimeAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * docs/CLAUDE.md §17 / docs/MODULES.md §16: overtime assignment + approved
 * leave must warn and must not be auto-approved. This exercises the
 * OvertimeLeaveConflictService integration against the real, existing
 * LeaveConflict table/model (no Leave file is modified for this — see
 * app/Domain/Overtime/Services/OvertimeLeaveConflictService.php).
 */
test('approving an overtime assignment that overlaps an approved leave is blocked and records a warning', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, array_merge(OVERTIME_PERMS, ['leave.conflicts.view', 'leave.conflicts.resolve']));
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $leaveType = LeaveType::factory()->create(['company_id' => $company->id]);

    LeaveRequest::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'leave_type_id' => $leaveType->id,
        'start_date' => '2026-03-01',
        'end_date' => '2026-03-05',
    ]);

    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-03-03',
        'status' => 'pending_hr',
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/approve");

    $response->assertStatus(422)->assertJsonPath('error', 'overtime_conflicts_with_approved_leave');

    $this->assertDatabaseHas('leave_conflicts', [
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'conflict_type' => 'overtime_on_approved_leave',
        'related_type' => 'overtime_assignment',
        'related_id' => $assignment->id,
        'status' => 'open',
    ]);

    $assignment->refresh();
    expect($assignment->status->value)->toBe('pending_hr');
});

test('resolving the conflict via the existing leave-conflict endpoint then allows approval', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, array_merge(OVERTIME_PERMS, ['leave.conflicts.view', 'leave.conflicts.resolve']));
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $leaveType = LeaveType::factory()->create(['company_id' => $company->id]);

    LeaveRequest::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'leave_type_id' => $leaveType->id,
        'start_date' => '2026-03-01',
        'end_date' => '2026-03-05',
    ]);

    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-03-03',
        'status' => 'pending_hr',
    ]);

    $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/approve")
        ->assertStatus(422);

    $conflict = LeaveConflict::where('related_type', 'overtime_assignment')->where('related_id', $assignment->id)->firstOrFail();

    $this->postJson("/api/companies/{$company->id}/leave-conflicts/{$conflict->id}/resolve", [
        'resolution_note' => 'Manager confirmed the employee will work despite the overlapping leave.',
    ])->assertStatus(200)->assertJsonPath('data.status', 'resolved');

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/approve");

    $response->assertStatus(200)->assertJsonPath('data.status', 'approved');
});

test('an overtime assignment on a date with no approved leave is unaffected', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, array_merge(OVERTIME_PERMS, ['leave.conflicts.view', 'leave.conflicts.resolve']));
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-04-01',
        'status' => 'pending_hr',
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$assignment->id}/approve");

    $response->assertStatus(200)->assertJsonPath('data.status', 'approved');
    $this->assertDatabaseCount('leave_conflicts', 0);
});
