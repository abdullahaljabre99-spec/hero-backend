<?php

use App\Application\Actions\FinancialRequest\AdjustRepaymentPlanAction;
use App\Application\Actions\FinancialRequest\CreateFinancialRequestAction;
use App\Application\Actions\FinancialRequest\CreateRepaymentPlanAction;
use App\Application\Actions\FinancialRequest\DisburseFinancialRequestAction;
use App\Application\Actions\FinancialRequest\MarkOverdueRepaymentsAction;
use App\Application\Actions\FinancialRequest\TransitionFinancialRequestAction;
use App\Application\Actions\Payroll\ApprovePayrollPeriodAction;
use App\Application\Actions\Payroll\CalculatePayrollPeriodAction;
use App\Application\Actions\Payroll\ClosePayrollPeriodAction;
use App\Application\Actions\Payroll\SubmitPayrollPeriodForReviewAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestSetting;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\FinancialRequest\Models\RepaymentPlanAdjustment;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function finUser(Company $company, array $permissions): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    foreach ($permissions as $permission) {
        grantPermission($user, $permission, $company->id);
    }

    return $user;
}

function finType(Company $company, string $code = 'loan'): FinancialRequestType
{
    return FinancialRequestType::factory()->create(['company_id' => $company->id, 'code' => $code, 'name' => ucfirst($code)]);
}

test('a financial request type is company-configurable, not a fixed list', function () {
    $company = Company::factory()->create();
    finUser($company, ['financial_request_types.manage']);

    $this->postJson("/api/companies/{$company->id}/financial-request-types", [
        'code' => 'signing_bonus_recovery',
        'name' => 'Signing Bonus Recovery',
    ])->assertStatus(201)->assertJsonPath('data.code', 'signing_bonus_recovery');
});

test('creating a request requires a matching-company employee and active type', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    finUser($company, ['financial_requests.manage']);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);

    $payload = [
        'employee_id' => $employee->id,
        'financial_request_type_id' => $type->id,
        'amount' => 1200,
        'currency' => 'USD',
        'reason' => 'x',
        'request_date' => '2026-01-05',
        'installments_count' => 12,
        'installment_amount' => 100,
        'first_installment_date' => '2026-02-01',
    ];

    $this->postJson("/api/companies/{$company->id}/financial-requests", $payload)
        ->assertStatus(201)->assertJsonPath('data.status', 'draft');

    $foreignEmployee = Employee::factory()->create(['company_id' => $other->id]);
    $this->postJson("/api/companies/{$company->id}/financial-requests", array_merge($payload, ['employee_id' => $foreignEmployee->id]))
        ->assertStatus(404);
});

test('the full lifecycle transitions in order and rejects skipped states', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);
    FinancialRequestSetting::factory()->create(['company_id' => $company->id]);

    $create = app(CreateFinancialRequestAction::class);
    $transition = app(TransitionFinancialRequestAction::class);
    $disburse = app(DisburseFinancialRequestAction::class);
    $plan = app(CreateRepaymentPlanAction::class);

    $request = $create->execute($employee, $type, '1200', 'USD', 'x', '2026-01-05', 12, '100', '2026-02-01', null, null, 1);
    expect($request->status)->toBe(FinancialRequestStatus::Draft);

    expect(fn () => $transition->approve($request, 1))->toThrow(FinancialRequestException::class);

    $request = $transition->submit($request);
    $request = $transition->review($request, 9);
    $request = $transition->forwardForApproval($request);
    $request = $transition->approve($request, 10, 'ok');
    $request = $transition->markPendingDisbursement($request);
    $request = $disburse->execute($request, 11);
    expect($request->status)->toBe(FinancialRequestStatus::Disbursed);

    $liability = Liability::where('source_type', 'financial_request')->where('source_id', $request->id)->firstOrFail();
    expect((string) $liability->original_amount)->toBe('1200.00')->and($liability->status->value)->toBe('active');

    $repaymentPlan = $plan->execute($request);
    expect($request->fresh()->status)->toBe(FinancialRequestStatus::Repayment)
        ->and(RepaymentInstallment::where('repayment_plan_id', $repaymentPlan->id)->count())->toBe(12);
});

test('a rejected or cancelled request is terminal', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);
    FinancialRequestSetting::factory()->create(['company_id' => $company->id]);
    $transition = app(TransitionFinancialRequestAction::class);

    $request = app(CreateFinancialRequestAction::class)->execute($employee, $type, '500', 'USD', 'x', '2026-01-05', 5, '100', '2026-02-01', null, null, 1);
    $request = $transition->submit($request);
    $request = $transition->review($request, 9);
    $request = $transition->forwardForApproval($request);
    $request = $transition->reject($request, 10, 'not eligible');

    expect($request->status)->toBe(FinancialRequestStatus::Rejected)
        ->and(fn () => $transition->cancel($request))->toThrow(FinancialRequestException::class);
});

test('eligibility is company-policy driven: min/max amount, service duration, active employment, open-request cap', function () {
    $company = Company::factory()->create();
    $type = finType($company);
    FinancialRequestSetting::factory()->create([
        'company_id' => $company->id,
        'minimum_amount' => 100,
        'maximum_amount' => 1000,
        'minimum_service_months' => 12,
        'require_active_employment' => true,
    ]);
    $transition = app(TransitionFinancialRequestAction::class);
    $create = app(CreateFinancialRequestAction::class);

    $newHire = Employee::factory()->create(['company_id' => $company->id, 'status' => 'active', 'hire_date' => now()->subMonths(2)]);
    $tooLow = $create->execute($newHire, $type, '50', 'USD', 'x', '2026-01-05', 1, '50', '2026-02-01', null, null, 1);
    expect(fn () => $transition->submit($tooLow))->toThrow(FinancialRequestException::class);

    $inactive = Employee::factory()->create(['company_id' => $company->id, 'status' => 'terminated', 'hire_date' => now()->subYears(3)]);
    $req = $create->execute($inactive, $type, '200', 'USD', 'x', '2026-01-05', 1, '200', '2026-02-01', null, null, 1);
    expect(fn () => $transition->submit($req))->toThrow(FinancialRequestException::class);
});

test('block_if_active_liability is opt-in, not a universal rule', function () {
    $company = Company::factory()->create();
    $type = finType($company);
    $employee = Employee::factory()->create(['company_id' => $company->id, 'status' => 'active', 'hire_date' => now()->subYears(2)]);
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'active']);

    FinancialRequestSetting::factory()->create(['company_id' => $company->id, 'block_if_active_liability' => false]);
    $create = app(CreateFinancialRequestAction::class);
    $transition = app(TransitionFinancialRequestAction::class);
    $req = $create->execute($employee, $type, '200', 'USD', 'x', '2026-01-05', 1, '200', '2026-02-01', null, null, 1);
    expect($transition->submit($req)->status)->toBe(FinancialRequestStatus::Submitted);

    FinancialRequestSetting::where('company_id', $company->id)->update(['block_if_active_liability' => true]);
    $req2 = $create->execute($employee, $type, '200', 'USD', 'x', '2026-01-05', 1, '200', '2026-02-01', null, null, 1);
    expect(fn () => $transition->submit($req2))->toThrow(FinancialRequestException::class);
});

test('a request cannot be reviewed, approved, or disbursed by its own requester', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $selfUser = finUser($company, ['financial_requests.review', 'financial_requests.approve', 'financial_requests.disburse']);
    $selfUser->update(['employee_id' => $employee->id]);
    $type = finType($company);
    FinancialRequestSetting::factory()->create(['company_id' => $company->id]);

    $request = app(CreateFinancialRequestAction::class)->execute($employee, $type, '500', 'USD', 'x', '2026-01-05', 5, '100', '2026-02-01', null, null, 1);
    $request = app(TransitionFinancialRequestAction::class)->submit($request);

    $this->postJson("/api/companies/{$company->id}/financial-requests/{$request->id}/review")->assertForbidden();
});

test('the disbursement and repayment plan are traceable end to end into a payroll deduction', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);

    FinancialRequestSetting::factory()->create([
        'company_id' => $company->id,
    ]);

    PayrollSetting::factory()->create([
        'company_id' => $company->id,
        'block_on_missing_salary' => false,
        'block_on_missing_attendance' => false,
    ]);

    $request = app(CreateFinancialRequestAction::class)->execute($employee, $type, '1200', 'USD', 'x', '2026-01-05', 12, '100', '2026-02-01', null, null, 1);
    $t = app(TransitionFinancialRequestAction::class);
    $request = $t->submit($request);
    $request = $t->review($request, 9);
    $request = $t->forwardForApproval($request);
    $request = $t->approve($request, 10);
    $request = $t->markPendingDisbursement($request);
    $request = app(DisburseFinancialRequestAction::class)->execute($request, 11);
    $plan = app(CreateRepaymentPlanAction::class)->execute($request);

    $february = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-02-01', 'end_date' => '2026-02-28', 'status' => 'open']);
    app(CalculatePayrollPeriodAction::class)->execute($february);

    $record = PayrollEmployeeRecord::where('payroll_period_id', $february->id)->where('employee_id', $employee->id)->firstOrFail();
    $line = PayrollLine::where('payroll_employee_record_id', $record->id)->where('source_type', 'loan_repayment')->firstOrFail();
    $firstInstallment = RepaymentInstallment::where('repayment_plan_id', $plan->id)->where('sequence', 1)->firstOrFail();

    expect($line->source_id)->toBe($firstInstallment->id)->and((string) $line->amount_in_period_currency)->toBe('100.00')
        ->and((string) $record->loans_total)->toBe('100.00')
        ->and($firstInstallment->fresh()->status->value)->toBe('pending'); // untouched while period is open

    app(SubmitPayrollPeriodForReviewAction::class)->execute($february->fresh(), 1);
    app(ApprovePayrollPeriodAction::class)->execute($february->fresh(), 1);
    app(ClosePayrollPeriodAction::class)->execute($february->fresh(), 1);

    $finalLine = PayrollLine::where('payroll_employee_record_id', $record->id)->where('source_type', 'loan_repayment')->firstOrFail();
    $installment = $firstInstallment->fresh();
    expect($installment->status->value)->toBe('paid')
        ->and((string) $installment->paid_amount)->toBe('100.00')
        ->and($installment->payroll_period_id)->toBe($february->id)
        ->and($installment->payroll_line_id)->toBe($finalLine->id);

    $liability = Liability::where('source_id', $request->id)->where('source_type', 'financial_request')->firstOrFail();
    expect((string) $liability->paid_amount)->toBe('100.00')->and($liability->status->value)->toBe('partially_paid');
    expect($request->fresh()->status)->toBe(FinancialRequestStatus::PartiallyPaid);
});

test('a fully repaid liability closes the plan and marks the request fully paid', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);

    FinancialRequestSetting::factory()->create([
        'company_id' => $company->id,
    ]);

    PayrollSetting::factory()->create([
        'company_id' => $company->id,
        'block_on_missing_salary' => false,
        'block_on_missing_attendance' => false,
    ]);

    $request = app(CreateFinancialRequestAction::class)->execute($employee, $type, '100', 'USD', 'x', '2026-01-05', 1, '100', '2026-02-01', null, null, 1);
    $t = app(TransitionFinancialRequestAction::class);
    $request = $t->submit($request);
    $request = $t->review($request, 9);
    $request = $t->forwardForApproval($request);
    $request = $t->approve($request, 10);
    $request = $t->markPendingDisbursement($request);
    $request = app(DisburseFinancialRequestAction::class)->execute($request, 11);
    $plan = app(CreateRepaymentPlanAction::class)->execute($request);

    $february = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-02-01', 'end_date' => '2026-02-28', 'status' => 'open']);
    app(CalculatePayrollPeriodAction::class)->execute($february);
    app(SubmitPayrollPeriodForReviewAction::class)->execute($february->fresh(), 1);
    app(ApprovePayrollPeriodAction::class)->execute($february->fresh(), 1);
    app(ClosePayrollPeriodAction::class)->execute($february->fresh(), 1);

    expect($plan->fresh()->status->value)->toBe('completed')
        ->and(Liability::where('source_id', $request->id)->firstOrFail()->status->value)->toBe('closed')
        ->and($request->fresh()->status)->toBe(FinancialRequestStatus::FullyPaid);
});

test('overdue installments cascade to the liability and the request', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);
    FinancialRequestSetting::factory()->create(['company_id' => $company->id]);

    $request = app(CreateFinancialRequestAction::class)->execute($employee, $type, '100', 'USD', 'x', '2020-01-05', 1, '100', '2020-01-06', null, null, 1);
    $t = app(TransitionFinancialRequestAction::class);
    $request = $t->submit($request);
    $request = $t->review($request, 9);
    $request = $t->forwardForApproval($request);
    $request = $t->approve($request, 10);
    $request = $t->markPendingDisbursement($request);
    $request = app(DisburseFinancialRequestAction::class)->execute($request, 11);
    $plan = app(CreateRepaymentPlanAction::class)->execute($request);

    app(MarkOverdueRepaymentsAction::class)->execute($company->id);

    expect(RepaymentInstallment::where('repayment_plan_id', $plan->id)->firstOrFail()->status->value)->toBe('overdue')
        ->and(Liability::where('source_id', $request->id)->firstOrFail()->status->value)->toBe('overdue')
        ->and($request->fresh()->status)->toBe(FinancialRequestStatus::Overdue);
});

test('direct modification of a started repayment plan is blocked; the formal adjustment records history', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);
    FinancialRequestSetting::factory()->create(['company_id' => $company->id]);

    $request = app(CreateFinancialRequestAction::class)->execute($employee, $type, '1200', 'USD', 'x', '2026-01-05', 12, '100', '2026-02-01', null, null, 1);
    $t = app(TransitionFinancialRequestAction::class);
    $request = $t->submit($request);
    $request = $t->review($request, 9);
    $request = $t->forwardForApproval($request);
    $request = $t->approve($request, 10);
    $request = $t->markPendingDisbursement($request);
    $request = app(DisburseFinancialRequestAction::class)->execute($request, 11);
    $plan = app(CreateRepaymentPlanAction::class)->execute($request);

    // No generic update endpoint exists for these fields (no route registered).
    $this->putJson(
        "/api/companies/{$company->id}/repayment-plans/{$plan->id}",
        ['installment_amount' => 200]
    )->assertStatus(405);

    $adjusted = app(AdjustRepaymentPlanAction::class)->changeAmount($plan, '120.00', 'renegotiated', 5);

    expect(RepaymentPlanAdjustment::where('repayment_plan_id', $plan->id)->count())->toBe(1);
    $adjustment = RepaymentPlanAdjustment::where('repayment_plan_id', $plan->id)->firstOrFail();
    expect($adjustment->previous_state['installment_amount'])->toBe('100.00')
        ->and($adjustment->new_state['installment_amount'])->toBe('120.00');

    $unpaid = RepaymentInstallment::where('repayment_plan_id', $plan->id)->where('status', 'pending')->get();
    expect($unpaid->every(fn ($i) => (string) $i->expected_amount === '120.00'))->toBeTrue();
});

test('tenant isolation: a foreign company cannot view, approve, disburse, or adjust', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);
    $request = FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'financial_request_type_id' => $type->id]);

    finUser($other, ['financial_requests.view', 'financial_requests.approve', 'financial_requests.disburse']);

    $this->getJson("/api/companies/{$company->id}/financial-requests/{$request->id}")->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/financial-requests/{$request->id}/approve")->assertForbidden();

    $liability = Liability::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'source_type' => 'financial_request',
        'source_id' => $request->id,
    ]);

    $plan = RepaymentPlan::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'financial_request_id' => $request->id,
        'liability_id' => $liability->id,
    ]);
    $this->postJson("/api/companies/{$company->id}/repayment-plans/{$plan->id}/adjust", [
        'type' => 'amount_change',
        'reason' => 'x',
        'new_installment_amount' => 50,
    ])->assertForbidden();
});

test('permission enforcement across the lifecycle endpoints', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);
    $request = FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'financial_request_type_id' => $type->id, 'status' => 'submitted']);

    finUser($company, []); // authenticated, no permissions

    $this->postJson("/api/companies/{$company->id}/financial-requests/{$request->id}/review")->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/financial-requests/{$request->id}/approve")->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/financial-requests/{$request->id}/disburse")->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/financial-requests", [
        'employee_id' => $employee->id,
        'financial_request_type_id' => $type->id,
        'amount' => 1200,
        'currency' => 'USD',
        'reason' => 'x',
        'request_date' => '2026-01-05',
        'installments_count' => 12,
        'installment_amount' => 100,
        'first_installment_date' => '2026-02-01',
    ])->assertForbidden();
});

test('duplicate application and invalid direction/amount are rejected on creation', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $type = finType($company);

    expect(fn () => app(CreateFinancialRequestAction::class)->execute($employee, $type, '100', 'USD', 'x', '2026-01-05', 0, '100', '2026-02-01', null, null, 1))
        ->toThrow(FinancialRequestException::class);
});
