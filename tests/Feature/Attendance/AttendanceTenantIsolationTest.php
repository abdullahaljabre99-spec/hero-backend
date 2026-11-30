<?php

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('attendance daily results never leak across companies when listed', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompany($actor, $companyA);
    grantAttendanceAccess($actor, $companyA);
    $companyB = Company::factory()->create();
    AttendanceDailyResult::factory()->create(['company_id' => $companyA->id]);
    AttendanceDailyResult::factory()->create(['company_id' => $companyB->id]);

    $response = $this->getJson("/api/companies/{$companyA->id}/attendance-daily-results");

    $response->assertStatus(200)->assertJsonCount(1, 'data');
});

test('an attendance exception belonging to another company cannot be resolved', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompany($actor, $companyA);
    grantAttendanceAccess($actor, $companyA);
    $companyB = Company::factory()->create();
    $exception = AttendanceException::factory()->create(['company_id' => $companyB->id]);

    $this->postJson("/api/companies/{$companyA->id}/attendance-exceptions/{$exception->id}/resolve", [
        'resolution_note' => 'Attempted cross-tenant resolution.',
    ])->assertStatus(404);
});

test('a correction request belonging to another company cannot be approved', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompany($actor, $companyA);
    grantAttendanceAccess($actor, $companyA);
    $companyB = Company::factory()->create();
    $correction = AttendanceCorrectionRequest::factory()->create(['company_id' => $companyB->id]);

    $this->postJson("/api/companies/{$companyA->id}/attendance-corrections/{$correction->id}/approve", [])
        ->assertStatus(404);
});

test('creating a raw movement for an employee of a different company is rejected', function () {
    $actor = actingUser();
    $companyA = Company::factory()->create();
    joinCompany($actor, $companyA);
    grantAttendanceAccess($actor, $companyA);
    $companyB = Company::factory()->create();
    $employeeOfB = Employee::factory()->for($companyB)->create();

    $this->postJson("/api/companies/{$companyA->id}/attendance-raw-movements", [
        'employee_id' => $employeeOfB->id,
        'occurred_at' => now()->toDateTimeString(),
        'movement_type' => 'in',
    ])->assertStatus(422)->assertJsonValidationErrors(['employee_id']);
});
