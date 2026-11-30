<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->action = app(SubmitLeaveRequestAction::class);
    $this->company = Company::factory()->create();
    defineLeaveWorkflow($this->company);
    $this->employee = Employee::factory()->create(['company_id' => $this->company->id]);
    $this->leaveType = LeaveType::factory()->create([
        'company_id' => $this->company->id,
        'annual_entitlement_days' => 21,
    ]);

    // Seed the account with an opening entitlement so submission has balance
    // to draw from.
    $balanceService = app(LeaveBalanceService::class);
    $account = $balanceService->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $balanceService->grantEntitlement($account, 21);
});

it('submits a valid leave request and reserves the balance', function () {
    $request = $this->action->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        startDate: Carbon::parse(now()->year.'-11-10'),
        endDate: Carbon::parse(now()->year.'-11-12'),
        halfDayStart: false,
        halfDayEnd: false,
        reason: 'Family event',
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($this->company),
    );

    expect($request->status->value)->toBe('pending');
    expect((float) $request->number_of_days)->toBe(3.0);

    $account = LeaveBalanceAccount::forCompany($this->company->id)
        ->where('employee_id', $this->employee->id)
        ->where('leave_type_id', $this->leaveType->id)
        ->first();

    expect((float) $account->reserved_days)->toBe(3.0);
});

it('rejects a request that exceeds the available balance', function () {
    expect(fn () => $this->action->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        startDate: Carbon::parse(now()->year.'-12-01'),
        endDate: Carbon::parse(now()->year.'-12-31'),
        halfDayStart: false,
        halfDayEnd: false,
        reason: null,
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($this->company),
    ))->toThrow(LeaveValidationException::class);
});

it('rejects an overlapping request against an existing pending request', function () {
    $this->action->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        startDate: Carbon::parse(now()->year.'-11-10'),
        endDate: Carbon::parse(now()->year.'-11-12'),
        halfDayStart: false,
        halfDayEnd: false,
        reason: null,
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($this->company),
    );

    try {
        $this->action->execute(
            companyId: $this->company->id,
            employeeId: $this->employee->id,
            leaveTypeId: $this->leaveType->id,
            startDate: Carbon::parse(now()->year.'-11-11'),
            endDate: Carbon::parse(now()->year.'-11-13'),
            halfDayStart: false,
            halfDayEnd: false,
            reason: null,
            attachmentPath: null,
            submittedByUserId: leaveSubmitterId($this->company),
        );
        $this->fail('Expected LeaveValidationException was not thrown.');
    } catch (LeaveValidationException $e) {
        expect($e->code)->toBe('conflicting_leave_period');
    }
});

it('rejects a request with an invalid date range', function () {
    expect(fn () => $this->action->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        startDate: Carbon::parse(now()->year.'-11-15'),
        endDate: Carbon::parse(now()->year.'-11-10'),
        halfDayStart: false,
        halfDayEnd: false,
        reason: null,
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($this->company),
    ))->toThrow(LeaveValidationException::class);
});

it('requires an attachment when the leave type mandates one', function () {
    $this->leaveType->update(['attachment_required' => true]);

    expect(fn () => $this->action->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        startDate: Carbon::parse(now()->year.'-11-10'),
        endDate: Carbon::parse(now()->year.'-11-11'),
        halfDayStart: false,
        halfDayEnd: false,
        reason: null,
        attachmentPath: null,
        submittedByUserId: leaveSubmitterId($this->company),
    ))->toThrow(LeaveValidationException::class);
});
