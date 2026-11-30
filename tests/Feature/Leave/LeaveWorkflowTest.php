<?php

use App\Application\Actions\Attendance\ApplyAttendanceCorrectionAction;
use App\Application\Actions\Attendance\CalculateDailyAttendanceAction;
use App\Application\Actions\Leave\ApproveLeaveRequestAction;
use App\Application\Actions\Leave\CancelLeaveRequestAction;
use App\Application\Actions\Leave\RejectLeaveRequestAction;
use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Models\LeaveConflict;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveAttendanceIntegrationService;
use App\Domain\Leave\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->submit = app(SubmitLeaveRequestAction::class);
    $this->approve = app(ApproveLeaveRequestAction::class);
    $this->reject = app(RejectLeaveRequestAction::class);
    $this->cancel = app(CancelLeaveRequestAction::class);

    $this->company = Company::factory()->create();
    defineLeaveWorkflow($this->company);
    $this->employee = Employee::factory()->create(['company_id' => $this->company->id]);
    $this->leaveType = LeaveType::factory()->create(['company_id' => $this->company->id]);

    $balanceService = app(LeaveBalanceService::class);
    $this->account = $balanceService->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $balanceService->grantEntitlement($this->account, 21);
});

function submitSample(object $t, string $start, string $end): LeaveRequest
{
    return $t->submit->execute(
        companyId: $t->company->id,
        employeeId: $t->employee->id,
        leaveTypeId: $t->leaveType->id,
        startDate: Carbon::parse($start),
        endDate: Carbon::parse($end),
        halfDayStart: false,
        halfDayEnd: false,
        reason: 'Test',
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($t->company),
    );
}

it('approving a pending request consumes the reserved balance and applies the attendance effect', function () {
    $request = submitSample($this, now()->year.'-11-10', now()->year.'-11-11');

    $approved = $this->approve->execute($this->company->id, $request->id, 99);

    expect($approved->status->value)->toBe('approved');
    expect($approved->attendance_effect_applied)->toBeTrue();

    $this->account->refresh();
    expect((float) $this->account->reserved_days)->toBe(0.0);
    expect((float) $this->account->used_days)->toBe(2.0);
});

it('rejecting a pending request releases the reservation without consuming balance', function () {
    $request = submitSample($this, now()->year.'-11-10', now()->year.'-11-11');

    $rejected = $this->reject->execute($this->company->id, $request->id, 99, 'No coverage available');

    expect($rejected->status->value)->toBe('rejected');
    expect($rejected->decision_reason)->toBe('No coverage available');

    $this->account->refresh();
    expect((float) $this->account->reserved_days)->toBe(0.0);
    expect((float) $this->account->used_days)->toBe(0.0);
    expect((float) $this->account->available_days)->toBe(21.0);
});

it('cancelling an approved request restores balance and reverses the attendance effect', function () {
    $request = submitSample($this, now()->year.'-11-10', now()->year.'-11-11');
    $this->approve->execute($this->company->id, $request->id, 99);

    $cancelled = $this->cancel->execute($this->company->id, $request->id, 99, 'Plans changed');

    expect($cancelled->status->value)->toBe('cancelled');
    expect($cancelled->attendance_effect_applied)->toBeFalse();
    expect(AttendanceDailyResult::query()->where('company_id', $this->company->id)
        ->where('employee_id', $this->employee->id)
        ->whereIn('date', [now()->year.'-11-10', now()->year.'-11-11'])
        ->where('day_status', 'leave')->exists())->toBeFalse();
    expect(AttendanceDailyResult::query()->where('company_id', $this->company->id)
        ->where('employee_id', $this->employee->id)
        ->whereDate('date', now()->year.'-11-10')
        ->value('day_status'))->toBe('potential_absence');

    $this->account->refresh();
    expect((float) $this->account->available_days)->toBe(21.0);
});

it('recalculates cancelled leave from preserved punches, keeps the review record through recalculation, and scopes changes', function () {
    $date = now()->year.'-11-10';
    $request = submitSample($this, $date, $date);
    $punch = AttendanceRawMovement::factory()->create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'occurred_at' => $date.' 09:00:00',
        'movement_type' => 'in',
    ]);
    $unrelated = AttendanceDailyResult::factory()->create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'date' => now()->year.'-11-12',
        'day_status' => 'present',
        'calculation_version' => 7,
    ]);
    $otherCompany = Company::factory()->create();
    $otherEmployee = Employee::factory()->create(['company_id' => $otherCompany->id]);
    $foreignResult = AttendanceDailyResult::factory()->create([
        'company_id' => $otherCompany->id,
        'employee_id' => $otherEmployee->id,
        'date' => $date,
        'day_status' => 'present',
        'calculation_version' => 4,
    ]);

    $this->approve->execute($this->company->id, $request->id, 99);
    $conflict = LeaveConflict::forCompany($this->company->id)->where('leave_request_id', $request->id)->firstOrFail();

    expect($conflict->status)->toBe('open');
    expect(AttendanceDailyResult::query()->where('company_id', $this->company->id)->where('employee_id', $this->employee->id)->whereDate('date', $date)->value('day_status'))->toBe('leave');

    // A normal recalculation must not erase a still-valid leave/punch review item.
    $recalculated = app(CalculateDailyAttendanceAction::class)->execute($this->employee, $date);
    expect($recalculated->day_status)->toBe('present');
    expect($conflict->fresh()->status)->toBe('open');

    $correction = AttendanceCorrectionRequest::factory()->create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'date' => $date,
        'correction_type' => AttendanceCorrectionRequest::TYPE_ADD_OUT,
        'new_time' => $date.' 17:00:00',
        'status' => AttendanceCorrectionRequest::STATUS_APPROVED,
    ]);
    app(ApplyAttendanceCorrectionAction::class)->execute($correction, 99);
    expect($conflict->fresh()->status)->toBe('open');

    $this->cancel->execute($this->company->id, $request->id, 99, 'Plans changed');

    $result = AttendanceDailyResult::query()->where('company_id', $this->company->id)
        ->where('employee_id', $this->employee->id)->whereDate('date', $date)->firstOrFail();
    expect($result->day_status)->toBe('present')
        ->and($result->first_in->toDateTimeString())->toBe($date.' 09:00:00')
        ->and($result->calculation_version)->toBe(4)
        ->and($conflict->fresh()->status)->toBe('resolved');

    $punchAfter = $punch->fresh();
    expect($punchAfter->occurred_at->toDateTimeString())->toBe($date.' 09:00:00')
        ->and($punchAfter->status)->toBe('received')
        ->and(AttendanceRawMovement::query()->where('company_id', $this->company->id)->where('employee_id', $this->employee->id)->whereDate('occurred_at', $date)->count())->toBe(2)
        ->and($unrelated->fresh()->calculation_version)->toBe(7)
        ->and($foreignResult->fresh()->calculation_version)->toBe(4);

    // Retrying reversal after completion is a no-op: no duplicate row or version bump.
    app(LeaveAttendanceIntegrationService::class)->reverseLeaveEffect($request->fresh(), 99);
    expect($result->fresh()->calculation_version)->toBe(4)
        ->and(AttendanceDailyResult::query()->where('company_id', $this->company->id)->where('employee_id', $this->employee->id)->whereDate('date', $date)->count())->toBe(1);
});

it('rolls back Leave cancellation and balance restoration when Attendance recalculation fails', function () {
    $date = now()->year.'-11-10';
    $request = submitSample($this, $date, $date);
    $this->approve->execute($this->company->id, $request->id, 99);

    $calculation = Mockery::mock(CalculateDailyAttendanceAction::class);
    $calculation->shouldReceive('execute')->once()->andThrow(new RuntimeException('calculation unavailable'));
    $this->app->instance(CalculateDailyAttendanceAction::class, $calculation);

    $cancel = new CancelLeaveRequestAction(
        app(LeaveBalanceService::class),
        app(LeaveAttendanceIntegrationService::class),
    );

    expect(fn () => $cancel->execute($this->company->id, $request->id, 99, 'Plans changed'))
        ->toThrow(RuntimeException::class);

    expect($request->fresh()->status->value)->toBe('approved')
        ->and($request->fresh()->attendance_effect_applied)->toBeTrue()
        ->and((float) $this->account->fresh()->used_days)->toBe(1.0)
        ->and(AttendanceDailyResult::query()->where('company_id', $this->company->id)->where('employee_id', $this->employee->id)->whereDate('date', $date)->value('day_status'))->toBe('leave');
});

it('cancelling a pending request releases the reservation without ever touching attendance', function () {
    $request = submitSample($this, now()->year.'-11-10', now()->year.'-11-11');

    $cancelled = $this->cancel->execute($this->company->id, $request->id, 1, 'No longer needed');

    expect($cancelled->status->value)->toBe('cancelled');
    expect($cancelled->attendance_effect_applied)->toBeFalse();

    $this->account->refresh();
    expect((float) $this->account->available_days)->toBe(21.0);
});

it('rejects approving an already-approved request (invalid transition)', function () {
    $request = submitSample($this, now()->year.'-11-10', now()->year.'-11-11');
    $this->approve->execute($this->company->id, $request->id, 99);

    expect(fn () => $this->approve->execute($this->company->id, $request->id, 99))
        ->toThrow(LeaveTransitionException::class);
});

it('rejects cancelling an already-rejected request (invalid transition)', function () {
    $request = submitSample($this, now()->year.'-11-10', now()->year.'-11-11');
    $this->reject->execute($this->company->id, $request->id, 99, 'Denied');

    expect(fn () => $this->cancel->execute($this->company->id, $request->id, 99, null))
        ->toThrow(LeaveTransitionException::class);
});

it('is idempotent when the attendance effect is applied for the same date twice', function () {
    if (! Schema::hasTable('attendance_daily_results')) {
        $this->markTestSkipped('attendance_daily_results table not present in this test environment.');
    }

    $request = submitSample($this, now()->year.'-11-10', now()->year.'-11-10');
    $this->approve->execute($this->company->id, $request->id, 99);

    $countAfterFirst = DB::table('attendance_daily_results')
        ->where('company_id', $this->company->id)
        ->where('employee_id', $this->employee->id)
        ->where('date', now()->year.'-11-10')
        ->count();

    // Re-apply directly through the integration service to simulate a retry.
    app(LeaveAttendanceIntegrationService::class)
        ->applyApprovedLeave($request->fresh());

    $countAfterSecond = DB::table('attendance_daily_results')
        ->where('company_id', $this->company->id)
        ->where('employee_id', $this->employee->id)
        ->where('date', now()->year.'-11-10')
        ->count();

    expect($countAfterFirst)->toBe(1);
    expect($countAfterSecond)->toBe(1);
});
