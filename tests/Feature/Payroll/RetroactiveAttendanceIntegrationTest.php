<?php

use App\Application\Actions\Attendance\ApplyAttendanceCorrectionAction;
use App\Application\Actions\Attendance\CalculateDailyAttendanceAction;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Services\AttendanceCalculationService;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Attendance recalculation whose resulting day_status is controlled by the
 * test, so these tests exercise ONLY the Phase 10 closed-period bridge
 * (ADR-29), not Phase 6's shift/punch logic (covered by its own tests).
 */
function fakeAttendanceStatus(string $status): object
{
    $fake = new class extends AttendanceCalculationService
    {
        public string $status = 'present';

        public function __construct() {}

        public function calculate(Employee $employee, string $date): array
        {
            return [
                'day_status' => $this->status, 'shift_id' => null, 'first_in' => null, 'first_out' => null,
                'second_in' => null, 'second_out' => null, 'work_minutes' => 0, 'late_minutes' => 0,
                'early_exit_minutes' => 0, 'overtime_candidate_minutes' => 0, 'conflict_status' => 'clean', 'exceptions' => [],
            ];
        }
    };
    $fake->status = $status;
    app()->instance(AttendanceCalculationService::class, $fake);

    return $fake;
}

function attendanceScenario(): array
{
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $january = PayrollPeriod::factory()->closed()->create([
        'company_id' => $company->id, 'period_label' => 'January 2026', 'start_date' => '2026-01-01', 'end_date' => '2026-01-31',
    ]);
    $record = PayrollEmployeeRecord::factory()->create([
        'company_id' => $company->id, 'payroll_period_id' => $january->id, 'employee_id' => $employee->id,
        'base_salary_amount' => 3000, 'gross_amount' => 3000, 'net_amount' => 3000, 'status' => 'approved',
    ]);
    $february = PayrollPeriod::factory()->create([
        'company_id' => $company->id, 'period_label' => 'February 2026', 'start_date' => '2026-02-01', 'end_date' => '2026-02-28', 'status' => 'open',
    ]);

    return [$company, $user, $employee, $january, $record, $february];
}

test('a correction against a day inside a closed payroll creates arrears and carries them into the next open payroll', function () {
    [$company, $user, $employee, $january, $record, $february] = attendanceScenario();
    AttendanceDailyResult::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'date' => '2026-01-12', 'day_status' => 'present']);
    $recordBefore = $record->fresh()->toArray();
    $periodBefore = $january->fresh()->toArray();

    $correction = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'date' => '2026-01-12',
        'correction_type' => AttendanceCorrectionRequest::TYPE_ADD_OUT, 'new_time' => '2026-01-12 17:00:00',
        'status' => AttendanceCorrectionRequest::STATUS_APPROVED,
    ]);
    fakeAttendanceStatus('absent');

    app(ApplyAttendanceCorrectionAction::class)->execute($correction, $user->id);

    $adjustment = RetroactiveAdjustment::where('employee_id', $employee->id)->firstOrFail();
    expect($adjustment->source_type)->toBe('attendance_correction')
        ->and($adjustment->source_id)->toBe($correction->id)
        ->and($adjustment->direction)->toBe('deduction')
        ->and((string) $adjustment->amount)->toBe('100.00') // 3000 / 30 standard month days
        ->and($adjustment->original_period_id)->toBe($january->id)
        ->and($adjustment->target_open_period_id)->toBe($february->id)
        ->and($adjustment->explanation)->toContain('January 2026')->toContain('present')->toContain('absent')
        ->and($adjustment->created_by_user_id)->toBe($user->id);

    // Closed payroll untouched.
    expect($record->fresh()->toArray())->toEqual($recordBefore)->and($january->fresh()->toArray())->toEqual($periodBefore);

    // Carried into February.
    $februaryRecord = PayrollEmployeeRecord::where('payroll_period_id', $february->id)->where('employee_id', $employee->id)->firstOrFail();
    expect((string) $februaryRecord->deductions_total)->toBe('100.00');
});

test('a closed-period day changing from absent to present creates an addition (refund)', function () {
    [$company, $user, $employee] = attendanceScenario();
    AttendanceDailyResult::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'date' => '2026-01-10', 'day_status' => 'absent']);
    fakeAttendanceStatus('present');

    app(CalculateDailyAttendanceAction::class)->execute($employee, '2026-01-10', $user->id);

    $adjustment = RetroactiveAdjustment::firstOrFail();
    expect($adjustment->direction)->toBe('addition')->and((string) $adjustment->amount)->toBe('100.00')->and($adjustment->source_type)->toBe('attendance_recalculation');
});

test('repeating the same recalculation does not create duplicate arrears', function () {
    [$company, $user, $employee] = attendanceScenario();
    AttendanceDailyResult::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'date' => '2026-01-10', 'day_status' => 'present']);
    fakeAttendanceStatus('absent');

    $action = app(CalculateDailyAttendanceAction::class);
    $action->execute($employee, '2026-01-10', $user->id);
    $action->execute($employee, '2026-01-10', $user->id);

    expect(RetroactiveAdjustment::count())->toBe(1);
});

test('a correction against a day in an OPEN payroll creates no arrears', function () {
    [$company, $user, $employee] = attendanceScenario();
    AttendanceDailyResult::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'date' => '2026-02-10', 'day_status' => 'present']);
    fakeAttendanceStatus('absent');

    app(CalculateDailyAttendanceAction::class)->execute($employee, '2026-02-10', $user->id);

    expect(RetroactiveAdjustment::count())->toBe(0)
        ->and(AttendanceDailyResult::where('employee_id', $employee->id)->whereDate('date', '2026-02-10')->value('day_status'))->toBe('absent');
});

test('a status change with no financial rule (not an absence change) creates no arrears', function () {
    [$company, $user, $employee] = attendanceScenario();
    AttendanceDailyResult::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'date' => '2026-01-10', 'day_status' => 'present']);
    fakeAttendanceStatus('late');

    app(CalculateDailyAttendanceAction::class)->execute($employee, '2026-01-10', $user->id);

    expect(RetroactiveAdjustment::count())->toBe(0);
});

test('no arrears are created when the closed payroll has no record for the employee', function () {
    [$company, $user] = attendanceScenario();
    $other = Employee::factory()->create(['company_id' => $company->id]);
    AttendanceDailyResult::factory()->create(['company_id' => $company->id, 'employee_id' => $other->id, 'date' => '2026-01-10', 'day_status' => 'present']);
    fakeAttendanceStatus('absent');

    app(CalculateDailyAttendanceAction::class)->execute($other, '2026-01-10', $user->id);

    expect(RetroactiveAdjustment::count())->toBe(0);
});

test('the daily attendance recalculation keeps working unchanged without an acting user (regression)', function () {
    [$company, , $employee] = attendanceScenario();
    fakeAttendanceStatus('absent');

    $result = app(CalculateDailyAttendanceAction::class)->execute($employee, '2026-01-10');

    expect($result->day_status)->toBe('absent')->and(RetroactiveAdjustment::count())->toBe(0);
});
