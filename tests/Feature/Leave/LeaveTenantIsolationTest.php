<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->companyA = Company::factory()->create();
    $this->companyB = Company::factory()->create();
    defineLeaveWorkflow($this->companyA);
    defineLeaveWorkflow($this->companyB);

    $this->employeeA = Employee::factory()->create(['company_id' => $this->companyA->id]);
    $this->employeeB = Employee::factory()->create(['company_id' => $this->companyB->id]);

    $this->leaveTypeA = LeaveType::factory()->create(['company_id' => $this->companyA->id]);
    $this->leaveTypeB = LeaveType::factory()->create(['company_id' => $this->companyB->id]);
});

it('scopes leave types to their own company', function () {
    expect(LeaveType::forCompany($this->companyA->id)->pluck('id'))->toEqual(collect([$this->leaveTypeA->id]));
    expect(LeaveType::forCompany($this->companyB->id)->pluck('id'))->toEqual(collect([$this->leaveTypeB->id]));
});

it('does not allow submitting a leave request against another company\'s leave type', function () {
    expect(fn () => app(SubmitLeaveRequestAction::class)->execute(
        companyId: $this->companyA->id,
        employeeId: $this->employeeA->id,
        leaveTypeId: $this->leaveTypeB->id,
        startDate: Carbon::parse(now()->year.'-11-10'),
        endDate: Carbon::parse(now()->year.'-11-10'),
        halfDayStart: false,
        halfDayEnd: false,
        reason: null,
        attachmentPath: null,
        submittedByUserId: 1,
    ))->toThrow(ModelNotFoundException::class);
});

it('scopes leave requests to their own company via forCompany', function () {
    $requestA = LeaveRequest::factory()->create([
        'company_id' => $this->companyA->id,
        'employee_id' => $this->employeeA->id,
        'leave_type_id' => $this->leaveTypeA->id,
    ]);

    $requestB = LeaveRequest::factory()->create([
        'company_id' => $this->companyB->id,
        'employee_id' => $this->employeeB->id,
        'leave_type_id' => $this->leaveTypeB->id,
    ]);

    expect(LeaveRequest::forCompany($this->companyA->id)->pluck('id')->all())->toBe([$requestA->id]);
    expect(LeaveRequest::forCompany($this->companyB->id)->pluck('id')->all())->toBe([$requestB->id]);
});

it('composite foreign key rejects a leave_balance_account row pointing at a leave_type from a different company', function () {
    expect(function () {
        LeaveBalanceAccount::create([
            'company_id' => $this->companyA->id,
            'employee_id' => $this->employeeA->id,
            'leave_type_id' => $this->leaveTypeB->id, // belongs to companyB
            'period_year' => now()->year,
        ]);
    })->toThrow(QueryException::class);
});
