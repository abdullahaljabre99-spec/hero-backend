<?php

use App\Application\Actions\Shift\AssignScheduleAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Organization\Models\Department;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use App\Domain\Shift\Models\WorkSchedule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Reporting/ReportingTestHelpers.php';

test('a shift-type work schedule requires a shift_id', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);

    $this->postJson("/api/companies/{$company->id}/work-schedules", [
        'name' => 'Standard', 'code' => 'STD', 'schedule_type' => WorkSchedule::TYPE_SHIFT,
    ])->assertStatus(422)->assertJsonValidationErrors(['shift_id']);
});

test('a no_punch work schedule does not require a shift_id', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);

    $this->postJson("/api/companies/{$company->id}/work-schedules", [
        'name' => 'Remote', 'code' => 'REM', 'schedule_type' => WorkSchedule::TYPE_NO_PUNCH,
    ])->assertStatus(201);
});

test('assigning a schedule creates a new assignment and closes the previous open-ended one', function () {
    $company = Company::factory()->create();
    $branch = rpBranch($company);
    rpUser($company, ['shifts.assignments.manage' => [['branch', $branch->id]]]);
    $employee = Employee::factory()->for($company)->create(['branch_id' => $branch->id]);
    $scheduleA = WorkSchedule::factory()->for($company)->create();
    $scheduleB = WorkSchedule::factory()->for($company)->create();

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/schedule-assignments", [
        'work_schedule_id' => $scheduleA->id,
        'effective_date' => '2026-01-01',
    ])->assertStatus(201);

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/schedule-assignments", [
        'work_schedule_id' => $scheduleB->id,
        'effective_date' => '2026-06-01',
    ])->assertStatus(201);

    $this->assertDatabaseCount('employee_schedule_assignments', 2);

    $this->assertDatabaseHas('employee_schedule_assignments', [
        'work_schedule_id' => $scheduleA->id,
        'effective_date' => '2026-01-01',
        'end_date' => '2026-05-31',
    ]);

    $this->assertDatabaseHas('employee_schedule_assignments', [
        'work_schedule_id' => $scheduleB->id,
        'effective_date' => '2026-06-01',
        'end_date' => null,
    ]);
});

test('company-wide shift permissions do not grant employee assignment access', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();
    $schedule = WorkSchedule::factory()->for($company)->create();
    $path = "/api/companies/{$company->id}/employees/{$employee->id}/schedule-assignments";

    foreach (['shifts.view', 'shifts.manage', 'shifts.assignments.manage'] as $permission) {
        rpUser($company, [$permission]);

        $this->getJson($path)->assertForbidden();
        $this->postJson($path, [
            'work_schedule_id' => $schedule->id,
            'effective_date' => '2026-06-01',
        ])->assertForbidden();
    }

    $this->assertDatabaseCount('employee_schedule_assignments', 0);
});

test('shifts.view permits assignment history only for an employee within the granted scope', function () {
    $company = Company::factory()->create();
    $branch = rpBranch($company);
    $inScope = rpEmployee($company, ['branch_id' => $branch->id]);
    $outOfScope = rpEmployee($company);
    $schedule = WorkSchedule::factory()->for($company)->create();
    EmployeeScheduleAssignment::query()->create([
        'company_id' => $company->id,
        'employee_id' => $inScope->id,
        'work_schedule_id' => $schedule->id,
        'effective_date' => '2026-01-01',
    ]);

    rpUser($company, ['shifts.view' => [['branch', $branch->id]]]);
    $path = "/api/companies/{$company->id}/employees";

    $this->getJson("{$path}/{$inScope->id}/schedule-assignments")
        ->assertOk()
        ->assertJsonPath('data.0.employee_id', $inScope->id);
    $this->getJson("{$path}/{$outOfScope->id}/schedule-assignments")->assertForbidden();
});

test('assignment history and creation are denied without the required permission', function () {
    $company = Company::factory()->create();
    $employee = rpEmployee($company);
    $schedule = WorkSchedule::factory()->for($company)->create();
    rpUser($company, []);

    $path = "/api/companies/{$company->id}/employees/{$employee->id}/schedule-assignments";

    $this->getJson($path)->assertForbidden();
    $this->postJson($path, [
        'work_schedule_id' => $schedule->id,
        'effective_date' => '2026-06-01',
    ])->assertForbidden();
    $this->assertDatabaseCount('employee_schedule_assignments', 0);
});

test('AssignScheduleAction denies missing permission or employee scope before writing', function () {
    $company = Company::factory()->create();
    $allowedBranch = rpBranch($company);
    $outsideBranch = rpBranch($company);
    $inScope = rpEmployee($company, ['branch_id' => $allowedBranch->id]);
    $outOfScope = rpEmployee($company, ['branch_id' => $outsideBranch->id]);
    $schedule = WorkSchedule::factory()->for($company)->create();
    $existing = EmployeeScheduleAssignment::query()->create([
        'company_id' => $company->id,
        'employee_id' => $outOfScope->id,
        'work_schedule_id' => $schedule->id,
        'effective_date' => '2026-01-01',
    ]);
    $payload = [
        'work_schedule_id' => $schedule->id,
        'effective_date' => '2026-06-01',
    ];

    rpUser($company, [
        'shifts.assignments.manage' => [['branch', $allowedBranch->id]],
    ]);
    expect(fn () => app(AssignScheduleAction::class)->execute($outOfScope, $payload))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('employee_schedule_assignments', 1);
    $this->assertDatabaseHas('employee_schedule_assignments', [
        'id' => $existing->id,
        'end_date' => null,
    ]);

    rpUser($company, ['shifts.assignments.manage']);
    expect(fn () => app(AssignScheduleAction::class)->execute($inScope, $payload))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('employee_schedule_assignments', 1);
    $this->assertDatabaseHas('employee_schedule_assignments', [
        'id' => $existing->id,
        'end_date' => null,
    ]);

    rpUser($company, []);
    expect(fn () => app(AssignScheduleAction::class)->execute($inScope, $payload))
        ->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('employee_schedule_assignments', 1);
    $this->assertDatabaseHas('employee_schedule_assignments', [
        'id' => $existing->id,
        'end_date' => null,
    ]);
});

test('assignment history and changes require direct-manager access within branch and department scopes', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $branch = rpBranch($company);
    $department = Department::factory()->create(['company_id' => $company->id]);
    $directInBranch = rpEmployee($company, [
        'manager_id' => $manager->id,
        'branch_id' => $branch->id,
    ]);
    $directInDepartment = rpEmployee($company, [
        'manager_id' => $manager->id,
        'department_id' => $department->id,
    ]);
    $directOutsideBranch = rpEmployee($company, ['manager_id' => $manager->id]);
    $peerInBranch = rpEmployee($company, ['branch_id' => $branch->id]);
    $peerInDepartment = rpEmployee($company, ['department_id' => $department->id]);
    $indirectInBranch = rpEmployee($company, [
        'manager_id' => $directInBranch->id,
        'branch_id' => $branch->id,
    ]);
    rpUser($company, [
        'shifts.assignments.manage' => [
            ['branch', $branch->id],
            ['department', $department->id],
        ],
        Permission::DIRECT_REPORTS_SCOPE => [['employees_under_manager', $manager->id]],
    ], $manager);
    $schedule = WorkSchedule::factory()->for($company)->create();
    $path = "/api/companies/{$company->id}/employees";

    $this->getJson("{$path}/{$directInBranch->id}/schedule-assignments")->assertOk();
    $this->getJson("{$path}/{$directInDepartment->id}/schedule-assignments")->assertOk();
    $this->getJson("{$path}/{$peerInBranch->id}/schedule-assignments")->assertForbidden();
    $this->getJson("{$path}/{$peerInDepartment->id}/schedule-assignments")->assertForbidden();
    $this->getJson("{$path}/{$directOutsideBranch->id}/schedule-assignments")->assertForbidden();
    $this->getJson("{$path}/{$indirectInBranch->id}/schedule-assignments")->assertForbidden();

    $payload = [
        'work_schedule_id' => $schedule->id,
        'effective_date' => '2026-06-01',
    ];
    $this->postJson("{$path}/{$directInBranch->id}/schedule-assignments", $payload)->assertCreated();
    $this->postJson("{$path}/{$directInDepartment->id}/schedule-assignments", $payload)->assertCreated();
    $this->postJson("{$path}/{$peerInBranch->id}/schedule-assignments", $payload)->assertForbidden();
    $this->postJson("{$path}/{$peerInDepartment->id}/schedule-assignments", $payload)->assertForbidden();
    $this->postJson("{$path}/{$directOutsideBranch->id}/schedule-assignments", $payload)->assertForbidden();
    $this->postJson("{$path}/{$indirectInBranch->id}/schedule-assignments", $payload)->assertForbidden();

    $this->assertDatabaseCount('employee_schedule_assignments', 2);
});

test('activeOn scope resolves the assignment governing a given historical date', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();
    $scheduleA = WorkSchedule::factory()->for($company)->create();

    EmployeeScheduleAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'work_schedule_id' => $scheduleA->id,
        'effective_date' => '2026-01-01',
        'end_date' => '2026-05-31',
    ]);

    $found = EmployeeScheduleAssignment::query()
        ->where('employee_id', $employee->id)
        ->activeOn('2026-03-15')
        ->first();

    expect($found)->not->toBeNull()
        ->and($found->work_schedule_id)->toBe($scheduleA->id);

    $notFound = EmployeeScheduleAssignment::query()
        ->where('employee_id', $employee->id)
        ->activeOn('2026-07-01')
        ->first();

    expect($notFound)->toBeNull();
});
