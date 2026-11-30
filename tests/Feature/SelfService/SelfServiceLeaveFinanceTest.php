<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/SelfServiceTestHelpers.php';

function ssLeaveSetup(Company $company, $employee): LeaveType
{
    defineLeaveWorkflow($company);
    $type = LeaveType::factory()->create(['company_id' => $company->id]);
    $svc = app(LeaveBalanceService::class);
    $svc->grantEntitlement($svc->findOrCreateAccount($company->id, $employee->id, $type->id, now()->year), 21);

    return $type;
}

it('lists only own leave balances and requests', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    $type = ssLeaveSetup($company, $me);
    ssLeaveSetup($company, $other);
    ssActor($company, null, $me);

    $balances = $this->getJson(ssUrl('leave-balances'))->assertOk()->json('data');
    expect($balances)->toHaveCount(1)->and($balances[0]['employee_id'])->toBe($me->id);

    LeaveRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $other->id, 'leave_type_id' => $type->id]);
    expect($this->getJson(ssUrl('leave-requests'))->assertOk()->json('data'))->toBeEmpty();
});

it('submits leave for the authenticated employee only, ignoring a supplied employee_id', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    $type = ssLeaveSetup($company, $me);
    ssActor($company, null, $me);

    $this->postJson(ssUrl('leave-requests'), [
        'leave_type_id' => $type->id, 'start_date' => now()->year.'-11-10', 'end_date' => now()->year.'-11-11',
        'employee_id' => $other->id, 'status' => 'approved',
    ])->assertCreated()->assertJsonPath('data.employee_id', $me->id)->assertJsonPath('data.status', 'pending');
});

it('rejects a leave type of another company', function () {
    $company = Company::factory()->create();
    $foreignType = LeaveType::factory()->create(['company_id' => Company::factory()->create()->id]);
    ssActor($company);

    $this->postJson(ssUrl('leave-requests'), [
        'leave_type_id' => $foreignType->id, 'start_date' => '2026-11-10', 'end_date' => '2026-11-11',
    ])->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
});

it('cancels an own pending leave and restores the reservation, but cannot touch another employees leave', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    $type = ssLeaveSetup($company, $me);
    $otherType = ssLeaveSetup($company, $other);
    $theirs = app(SubmitLeaveRequestAction::class)->execute(
        $company->id, $other->id, $otherType->id, Carbon::parse(now()->year.'-11-17'), Carbon::parse(now()->year.'-11-18'), false, false, null, null, leaveSubmitterId($company),
    );
    ssActor($company, null, $me);

    $id = $this->postJson(ssUrl('leave-requests'), [
        'leave_type_id' => $type->id, 'start_date' => now()->year.'-11-10', 'end_date' => now()->year.'-11-11',
    ])->assertCreated()->json('data.id');

    $this->postJson(ssUrl("leave-requests/{$theirs->id}/cancel"))->assertNotFound();
    expect($theirs->fresh()->status->value)->toBe('pending');

    $this->postJson(ssUrl("leave-requests/{$id}/cancel"), ['cancellation_reason' => 'plans changed'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson(ssUrl("leave-requests/{$id}/cancel"))->assertStatus(409)->assertJsonPath('error', 'invalid_leave_transition');
});

it('separates viewing from requesting leave by permission', function () {
    $company = Company::factory()->create();
    ssActor($company, ['self_service.leave.view']);

    $this->getJson(ssUrl('leave-balances'))->assertOk();
    $this->postJson(ssUrl('leave-requests'), [])->assertForbidden();
});

function ssPayslip(Company $company, $employee, string $state, int $month = 1): PayrollEmployeeRecord
{
    $start = Carbon::create(2026, $month, 1);
    $period = PayrollPeriod::factory()->{$state}()->create(['company_id' => $company->id, 'currency' => 'USD', 'start_date' => $start->toDateString(), 'end_date' => $start->copy()->endOfMonth()->toDateString()]);

    return PayrollEmployeeRecord::factory()->calculated()->create([
        'company_id' => $company->id, 'payroll_period_id' => $period->id, 'employee_id' => $employee->id, 'currency' => 'USD',
        'base_salary_amount' => '1000.00', 'gross_amount' => '1000.00', 'net_amount' => '1000.00',
    ]);
}

it('shows payslips of closed periods only and only the own ones', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    $closed = ssPayslip($company, $me, 'closed');
    $open = ssPayslip($company, $me, 'approved', 2);
    $theirs = ssPayslip($company, $other, 'closed', 3);
    ssActor($company, null, $me);

    $ids = collect($this->getJson(ssUrl('payslips'))->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toBe([$closed->id]);

    $this->getJson(ssUrl("payslips/{$closed->id}"))->assertOk()->assertJsonPath('data.net_amount', '1000.00');
    $this->getJson(ssUrl("payslips/{$open->id}"))->assertNotFound();
    $this->getJson(ssUrl("payslips/{$theirs->id}"))->assertNotFound();
});

it('does not expose payslips across companies', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $foreign = ssPayslip($b, lcEmployee($b), 'closed');
    ssActor($a);

    $this->getJson(ssUrl("payslips/{$foreign->id}"))->assertNotFound();
});

function ssLoanType(Company $company)
{
    return FinancialRequestType::factory()->create(['company_id' => $company->id, 'code' => 'adv']);
}

function ssLoanBody($type, array $over = []): array
{
    return $over + [
        'financial_request_type_id' => $type->id, 'amount' => '300.00', 'currency' => 'USD', 'reason' => 'Rent',
        'request_date' => '2026-03-01', 'installments_count' => 3, 'installment_amount' => '100.00', 'first_installment_date' => '2026-04-01',
    ];
}

it('creates, submits and cancels an own financial request but cannot decide it', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $type = ssLoanType($company);
    ssActor($company, null, $me);

    $id = $this->postJson(ssUrl('financial-requests'), ssLoanBody($type, ['employee_id' => 999, 'status' => 'approved']))
        ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

    expect(FinancialRequest::withoutGlobalScopes()->find($id)->employee_id)->toBe($me->id);

    $this->postJson(ssUrl("financial-requests/{$id}/submit"))->assertOk()->assertJsonPath('data.status', 'submitted');
    $this->postJson(ssUrl("financial-requests/{$id}/cancel"))->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson(ssUrl("financial-requests/{$id}/approve"))->assertNotFound();
});

it('cannot see or act on another employees financial request', function () {
    $company = Company::factory()->create();
    $other = lcEmployee($company);
    $type = ssLoanType($company);
    $theirs = FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $other->id, 'financial_request_type_id' => $type->id]);
    ssActor($company);

    expect($this->getJson(ssUrl('financial-requests'))->assertOk()->json('data'))->toBeEmpty();
    $this->getJson(ssUrl("financial-requests/{$theirs->id}"))->assertNotFound();
    $this->postJson(ssUrl("financial-requests/{$theirs->id}/submit"))->assertNotFound();
    $this->postJson(ssUrl("financial-requests/{$theirs->id}/cancel"))->assertNotFound();
});

it('refuses a financial request with an invalid plan or another companys type', function () {
    $company = Company::factory()->create();
    $foreignType = ssLoanType(Company::factory()->create());
    $type = ssLoanType($company);
    ssActor($company);

    $this->postJson(ssUrl('financial-requests'), ssLoanBody($foreignType))->assertUnprocessable()->assertJsonValidationErrors('financial_request_type_id');
    $this->postJson(ssUrl('financial-requests'), ssLoanBody($type, ['installments_count' => 0]))->assertUnprocessable();
});

it('lists own liabilities only', function () {
    $company = Company::factory()->create();
    $me = lcEmployee($company);
    $other = lcEmployee($company);
    foreach ([$me, $other] as $e) {
        Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $e->id]);
    }
    ssActor($company, null, $me);

    expect($this->getJson(ssUrl('liabilities'))->assertOk()->json('data'))->toHaveCount(1);
});
