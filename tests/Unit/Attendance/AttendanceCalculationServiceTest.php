<?php

use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Services\AttendanceCalculationService;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use App\Domain\Shift\Models\Shift;
use App\Domain\Shift\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * HERO spec §71: an approved leave day must not appear as an absence. These tests pin the
 * Leave -> Attendance recalculation behaviour. Helper names carry a distinctive prefix to avoid
 * collisions with helpers declared in other test files loaded into the same process.
 */
function attendanceLeaveTestSetup(): array
{
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();
    $shift = Shift::factory()->for($company)->create([
        'start_time' => '09:00:00', 'end_time' => '17:00:00', 'break_minutes' => 60,
        'grace_period_minutes' => 10, 'workdays' => [1, 2, 3, 4, 5],
    ]);
    $schedule = WorkSchedule::factory()->for($company)->create([
        'schedule_type' => WorkSchedule::TYPE_SHIFT,
        'shift_id' => $shift->id,
    ]);
    EmployeeScheduleAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'work_schedule_id' => $schedule->id,
        'shift_id' => $shift->id,
        'effective_date' => '2026-01-01',
        'end_date' => null,
    ]);

    return [$company, $employee];
}

function attendanceLeaveTestRequest(Company $company, Employee $employee, array $overrides = [], array $typeOverrides = []): LeaveRequest
{
    $type = LeaveType::factory()->create(array_merge(['company_id' => $company->id], $typeOverrides));

    return LeaveRequest::factory()->create(array_merge([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-01-05', // Monday
        'end_date' => '2026-01-07',
        'half_day_start' => false,
        'half_day_end' => false,
        'status' => 'approved',
    ], $overrides));
}

test('an approved full-day leave without punches is a leave day, not an absence', function () {
    [$company, $employee] = attendanceLeaveTestSetup();
    attendanceLeaveTestRequest($company, $employee);

    $result = (new AttendanceCalculationService)->calculate($employee, '2026-01-06');

    expect($result['day_status'])->toBe('leave')
        ->and($result['exceptions'])->toBeEmpty()
        ->and($result['conflict_status'])->toBe('clean')
        ->and($result['work_minutes'])->toBe(0);
});

test('the first and last day of an approved leave are both leave days', function () {
    [$company, $employee] = attendanceLeaveTestSetup();
    attendanceLeaveTestRequest($company, $employee);

    $service = new AttendanceCalculationService;

    expect($service->calculate($employee, '2026-01-05')['day_status'])->toBe('leave')
        ->and($service->calculate($employee, '2026-01-07')['day_status'])->toBe('leave');
});

test('the day after the leave ends is still evaluated as a potential absence', function () {
    [$company, $employee] = attendanceLeaveTestSetup();
    attendanceLeaveTestRequest($company, $employee);

    $result = (new AttendanceCalculationService)->calculate($employee, '2026-01-08');

    expect($result['day_status'])->toBe('potential_absence');
});

test('pending, rejected and cancelled leave do not hide an absence', function (string $status) {
    [$company, $employee] = attendanceLeaveTestSetup();
    attendanceLeaveTestRequest($company, $employee, ['status' => $status]);

    $result = (new AttendanceCalculationService)->calculate($employee, '2026-01-06');

    expect($result['day_status'])->toBe('potential_absence');
})->with(['pending', 'rejected', 'cancelled']);

test('leave of a type that does not affect attendance does not hide an absence', function () {
    [$company, $employee] = attendanceLeaveTestSetup();
    attendanceLeaveTestRequest($company, $employee, [], ['affects_attendance' => false]);

    $result = (new AttendanceCalculationService)->calculate($employee, '2026-01-06');

    expect($result['day_status'])->toBe('potential_absence');
});

test('approved leave of another employee or another company is ignored', function () {
    [$company, $employee] = attendanceLeaveTestSetup();
    $colleague = Employee::factory()->for($company)->create();
    attendanceLeaveTestRequest($company, $colleague);

    $otherCompany = Company::factory()->create();
    $otherEmployee = Employee::factory()->for($otherCompany)->create();
    attendanceLeaveTestRequest($otherCompany, $otherEmployee);

    $result = (new AttendanceCalculationService)->calculate($employee, '2026-01-06');

    expect($result['day_status'])->toBe('potential_absence');
});

test('a punch on an approved leave day is never discarded by the calculation', function () {
    [$company, $employee] = attendanceLeaveTestSetup();
    attendanceLeaveTestRequest($company, $employee);
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'occurred_at' => '2026-01-06 09:00:00', 'movement_type' => 'in']);
    AttendanceRawMovement::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'occurred_at' => '2026-01-06 17:00:00', 'movement_type' => 'out']);

    $result = (new AttendanceCalculationService)->calculate($employee, '2026-01-06');

    // Existing behaviour is preserved: the punches are still calculated (spec §71 forbids deleting them);
    // the punch-on-leave review item is the LeaveConflict raised by LeaveAttendanceIntegrationService.
    expect($result['first_in'])->not->toBeNull()
        ->and($result['work_minutes'])->toBe(420);
});

test('ignored raw movements do not contribute to daily attendance or payroll evidence', function () {
    [$company, $employee] = attendanceLeaveTestSetup();

    AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'occurred_at' => '2026-01-06 09:00:00',
        'movement_type' => 'in',
        'status' => 'ignored',
    ]);
    AttendanceRawMovement::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'occurred_at' => '2026-01-06 17:00:00',
        'movement_type' => 'out',
        'status' => 'ignored',
    ]);

    $result = (new AttendanceCalculationService)->calculate($employee, '2026-01-06');

    expect($result['day_status'])->toBe('potential_absence')
        ->and($result['first_in'])->toBeNull()
        ->and($result['first_out'])->toBeNull()
        ->and($result['work_minutes'])->toBe(0);
});
