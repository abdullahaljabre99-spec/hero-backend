<?php

use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('triggering calculation for an employee/date creates a daily result', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'occurred_at' => '2026-01-05 09:00:00', 'movement_type' => 'in']);
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'occurred_at' => '2026-01-05 17:00:00', 'movement_type' => 'out']);

    $response = $this->postJson(
        "/api/companies/{$company->id}/employees/{$employee->id}/attendance-daily-results/calculate",
        ['date' => '2026-01-05']
    );

    $response->assertStatus(200)->assertJsonPath('data.calculation_version', 1);

    $this->assertDatabaseHas('attendance_daily_results', [
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-01-05',
        'calculation_version' => 1,
    ]);
});

test('recalculating the same employee/date overwrites the row and bumps calculation_version, never creating a second row', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);
    $employee = Employee::factory()->for($company)->create();
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'occurred_at' => '2026-01-05 09:00:00', 'movement_type' => 'in']);

    $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/attendance-daily-results/calculate", ['date' => '2026-01-05'])
        ->assertStatus(200);

    // A late punch arrives, then we recalculate.
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'occurred_at' => '2026-01-05 17:00:00', 'movement_type' => 'out']);

    $response = $this->postJson("/api/companies/{$company->id}/employees/{$employee->id}/attendance-daily-results/calculate", ['date' => '2026-01-05']);

    $response->assertStatus(200)->assertJsonPath('data.calculation_version', 2);

    $this->assertDatabaseCount('attendance_daily_results', 1);
});
