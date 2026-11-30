<?php

use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function payrollUser(Company $company, array $permissions): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    foreach ($permissions as $permission) {
        grantPermission($user, $permission, $company->id);
    }

    return $user;
}

test('opening a payroll period rejects an overlapping date range', function () {
    $company = Company::factory()->create();
    payrollUser($company, ['payroll.periods.manage']);

    PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31']);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-periods", [
        'period_label' => 'January (duplicate)',
        'start_date' => '2026-01-15',
        'end_date' => '2026-02-15',
        'currency' => 'USD',
    ]);

    $response->assertStatus(422)->assertJsonPath('error', 'payroll_period_already_exists');
});

test('calculating a period produces base salary, absence deduction, unpaid leave deduction, overtime and component lines', function () {
    $company = Company::factory()->create();
    payrollUser($company, ['payroll.periods.manage']);

    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'current_salary' => 3000,
        'salary_currency' => 'USD',
    ]);

    $period = PayrollPeriod::factory()->create([
        'company_id' => $company->id,
        'start_date' => '2026-02-01',
        'end_date' => '2026-02-28',
        'currency' => 'USD',
    ]);

    // Attendance: one absent day.
    AttendanceDailyResult::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-05',
        'day_status' => AttendanceDailyResult::STATUS_ABSENT,
    ]);

    // Unpaid leave (approved, affects payroll).
    $leaveType = LeaveType::factory()->create([
        'company_id' => $company->id,
        'is_paid' => false,
        'affects_payroll' => true,
    ]);
    LeaveRequest::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'leave_type_id' => $leaveType->id,
        'start_date' => '2026-02-10',
        'end_date' => '2026-02-11',
        'number_of_days' => 2,
    ]);

    // Approved-for-payroll overtime.
    $assignment = OvertimeAssignment::factory()->approved()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'date' => '2026-02-15',
    ]);
    OvertimeResult::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'overtime_assignment_id' => $assignment->id,
        'date' => '2026-02-15',
        'status' => 'approved_for_payroll',
        'actual_minutes' => 120,
        'approved_minutes' => 120,
    ]);

    // A fixed allowance component.
    PayrollComponent::factory()->create([
        'company_id' => $company->id,
        'name' => 'Transport Allowance',
        'category' => 'allowance',
        'type' => 'addition',
        'amount_type' => 'fixed',
        'fixed_amount' => 150,
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate");
    $response->assertStatus(200);

    $records = $this->getJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/records");
    $records->assertStatus(200);

    $record = $records->json('data.0');
    expect($record['base_salary_amount'])->toBe('3000.00');
    expect($record['allowances_total'])->toBe('150.00');
    // daily rate = 3000/30 = 100; 1 absent day = 100 deducted; 2 unpaid leave days = 200 deducted.
    expect($record['deductions_total'])->toBe('300.00');
    // overtime: hourly rate = 100/8 = 12.5; 120 minutes = 2h; multiplier default 1.0 => 25.00
    expect($record['overtime_total'])->toBe('25.00');
    expect($record['gross_amount'])->toBe('3175.00'); // 3000 + 150 + 25
    expect($record['net_amount'])->toBe('2875.00'); // 3175 - 300

    $sourceTypes = collect($record['lines'])->pluck('source_type')->sort()->values()->all();
    expect($sourceTypes)->toContain('base_salary', 'attendance_absence', 'leave_deduction', 'overtime', 'payroll_component');
});

test('recalculating a period preserves manual adjustment lines', function () {
    $company = Company::factory()->create();
    $user = payrollUser($company, ['payroll.periods.manage', 'payroll.manual_adjustments.manage']);

    $employee = Employee::factory()->create(['company_id' => $company->id, 'current_salary' => 1000, 'salary_currency' => 'USD']);
    $period = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'currency' => 'USD']);

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate")->assertStatus(200);

    $recordId = $this->getJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/records")->json('data.0.id');

    $this->postJson("/api/companies/{$company->id}/payroll-employee-records/{$recordId}/manual-adjustments", [
        'new_value' => 75,
        'direction' => 'addition',
        'reason' => 'One-off bonus approved by HR.',
    ])->assertStatus(201);

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate")->assertStatus(200);

    $record = $this->getJson("/api/companies/{$company->id}/payroll-employee-records/{$recordId}")->json('data');
    $manualLines = collect($record['lines'])->where('source_type', 'manual_adjustment');
    expect($manualLines)->toHaveCount(1);
    expect($record['other_additions_total'])->toBe('75.00');
});

test('final approval is blocked while a blocking warning is unresolved, and the exact reason is surfaced', function () {
    $company = Company::factory()->create();
    payrollUser($company, ['payroll.periods.manage', 'payroll.periods.approve']);

    // Employee with NO salary -> employee_without_salary warning, blocking by default.
    Employee::factory()->create(['company_id' => $company->id, 'current_salary' => null]);
    $period = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-04-01', 'end_date' => '2026-04-30', 'currency' => 'USD']);

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate")->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/submit")->assertStatus(200);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/approve");

    $response->assertStatus(422)->assertJsonPath('error', 'payroll_blocking_warnings_present');
});

test('a full happy-path period reaches approved, then closed, and marks its overtime result paid then closed', function () {
    $company = Company::factory()->create();
    payrollUser($company, ['payroll.periods.manage', 'payroll.periods.approve', 'payroll.periods.close']);

    $employee = Employee::factory()->create(['company_id' => $company->id, 'current_salary' => 2000, 'salary_currency' => 'USD']);
    $period = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-05-01', 'end_date' => '2026-05-31', 'currency' => 'USD']);

    $assignment = OvertimeAssignment::factory()->approved()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'date' => '2026-05-10']);
    $result = OvertimeResult::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'overtime_assignment_id' => $assignment->id,
        'date' => '2026-05-10',
        'status' => 'approved_for_payroll',
        'actual_minutes' => 60,
        'approved_minutes' => 60,
    ]);

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate")->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/submit")->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/approve")->assertStatus(200)->assertJsonPath('data.status', 'approved');

    expect($result->fresh()->status->value)->toBe('paid');

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/close")
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'closed');

    expect($result->fresh()->status->value)->toBe('closed');

    // Closed payroll is a hard lock.
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate")
        ->assertStatus(409)
        ->assertJsonPath('error', 'payroll_period_closed');
});

test('reopening remains disabled even when a user holds the legacy permission', function () {
    $company = Company::factory()->create();
    $user = payrollUser($company, ['payroll.periods.manage', 'payroll.periods.approve', 'payroll.periods.close']);

    Employee::factory()->create(['company_id' => $company->id, 'current_salary' => 1000, 'salary_currency' => 'USD']);
    $period = PayrollPeriod::factory()->closed()->create(['company_id' => $company->id, 'start_date' => '2026-06-01', 'end_date' => '2026-06-30', 'currency' => 'USD']);

    grantPermission($user, 'payroll.periods.reopen', $company->id);

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/reopen", [
        'reason' => 'Employee salary was corrected after closure.',
    ])->assertStatus(403);
    expect($period->fresh()->status->value)->toBe('closed');
});
