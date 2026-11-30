<?php

use App\Application\Actions\Attendance\CalculateDailyAttendanceAction;
use App\Application\Actions\Leave\ApproveLeaveRequestAction;
use App\Application\Actions\Leave\ResolveLeaveConflictAction;
use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveConflict;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    if (! Schema::hasTable('attendance_raw_movements')) {
        $this->markTestSkipped('attendance_raw_movements table not present in this test environment.');
    }

    $this->submit = app(SubmitLeaveRequestAction::class);
    $this->approve = app(ApproveLeaveRequestAction::class);

    $this->company = Company::factory()->create();
    defineLeaveWorkflow($this->company);
    $this->employee = Employee::factory()->create(['company_id' => $this->company->id]);
    $this->leaveType = LeaveType::factory()->create(['company_id' => $this->company->id]);

    $balanceService = app(LeaveBalanceService::class);
    $account = $balanceService->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $balanceService->grantEntitlement($account, 21);
});

it('flags a punch found on an approved leave day as an open conflict without altering the punch', function () {
    $date = now()->year.'-11-10';

    DB::table('attendance_raw_movements')->insert([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'occurred_at' => $date.' 09:00:00',
        'movement_type' => 'in',
        'source' => 'manual',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $request = $this->submit->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        startDate: Carbon::parse($date),
        endDate: Carbon::parse($date),
        halfDayStart: false,
        halfDayEnd: false,
        reason: null,
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($this->company),
    );

    $this->approve->execute($this->company->id, $request->id, 99);

    $conflict = LeaveConflict::forCompany($this->company->id)->first();

    expect($conflict)->not->toBeNull();
    expect($conflict->conflict_type)->toBe('punch_on_approved_leave');
    expect($conflict->status)->toBe('open');

    $punchStillExists = DB::table('attendance_raw_movements')
        ->where('company_id', $this->company->id)
        ->where('employee_id', $this->employee->id)
        ->exists();
    expect($punchStillExists)->toBeTrue();
});

it('records a conflict when the punch arrives after leave approval and recalculation runs', function () {
    $date = now()->year.'-11-10';
    $request = $this->submit->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        startDate: Carbon::parse($date),
        endDate: Carbon::parse($date),
        halfDayStart: false,
        halfDayEnd: false,
        reason: null,
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($this->company),
    );
    $this->approve->execute($this->company->id, $request->id, 99);

    expect(LeaveConflict::forCompany($this->company->id)->exists())->toBeFalse();

    DB::table('attendance_raw_movements')->insert([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'occurred_at' => $date.' 09:00:00',
        'movement_type' => 'in',
        'source' => 'manual',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(CalculateDailyAttendanceAction::class)->execute($this->employee, $date);
    app(CalculateDailyAttendanceAction::class)->execute($this->employee, $date);

    $conflict = LeaveConflict::forCompany($this->company->id)
        ->where('leave_request_id', $request->id)
        ->whereDate('conflict_date', $date)
        ->sole();
    expect($conflict->leave_request_id)->toBe($request->id)
        ->and($conflict->status)->toBe('open')
        ->and(DB::table('attendance_raw_movements')->where('company_id', $this->company->id)->count())->toBe(1);
});

it('records who resolved a conflict and when', function () {
    $request = LeaveRequest::factory()->create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'leave_type_id' => $this->leaveType->id,
    ]);

    $conflict = LeaveConflict::create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'leave_request_id' => $request->id,
        'conflict_date' => now()->toDateString(),
        'conflict_type' => 'punch_on_approved_leave',
        'status' => 'open',
    ]);

    $resolved = app(ResolveLeaveConflictAction::class)->execute($this->company->id, $conflict->id, 42, 'Confirmed employee returned early; punch is valid.');

    expect($resolved->status)->toBe('resolved');
    expect($resolved->resolved_by_user_id)->toBe(42);
    expect($resolved->resolution_note)->toBe('Confirmed employee returned early; punch is valid.');
    expect($resolved->resolved_at)->not->toBeNull();
});
