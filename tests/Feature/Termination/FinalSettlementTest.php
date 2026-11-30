<?php

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\FinalSettlementLine;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationCaseEvent;
use App\Domain\Termination\Models\TerminationLiabilityCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

/** Case in the settlement stage for a 1000 USD employee, effective 2026-03-10 (10 day window from 2026-03-01). */
function fsSetup(array $employee = []): array
{
    $company = Company::factory()->create();
    $emp = lcEmployee($company, $employee);
    tmActor($company);
    $id = tmCreate($company, $emp, tmReason($company));
    tmDrive($company, $id, 'settlement');

    return [$company, $emp, $id];
}

function fsLines(int $caseId, ?string $category = null)
{
    $settlement = FinalSettlement::withoutGlobalScopes()->where('termination_case_id', $caseId)->first();
    $query = FinalSettlementLine::withoutGlobalScopes()->where('final_settlement_id', $settlement->id)->where('calculation_version', $settlement->calculation_version);

    return $category === null ? $query->get() : $query->where('category', $category)->get();
}

it('computes salary to the last day from the configured payroll standard month', function () {
    [$company, , $id] = fsSetup();

    $response = tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    $response->assertJsonPath('data.status', 'calculated')
        ->assertJsonPath('data.calculation_context.window_days', 10)
        ->assertJsonPath('data.calculation_context.standard_month_days', 30)
        ->assertJsonPath('data.total_dues', '333.33')
        ->assertJsonPath('data.net_amount', '333.33')
        ->assertJsonPath('data.payable_amount', '333.33')
        ->assertJsonPath('data.shortfall_amount', '0.00');

    $salary = fsLines($id, 'salary')->first();
    expect($salary->direction)->toBe('due')->and($salary->source_type)->toBe('employee')->and($salary->basis)->toContain('standard month days');
});

it('starts the salary window the day after the latest closed payroll period', function () {
    [$company, $emp, $id] = fsSetup();
    lcClosedPeriod($company, $emp, '2026-02-01', '2026-02-28', 'February 2026');

    $response = tmPost($company, "terminations/{$id}/settlement/calculate")->assertOk();

    $response->assertJsonPath('data.calculation_context.salary_from_date', '2026-03-01')->assertJsonPath('data.calculation_context.window_days', 10);
});

it('refuses a salary window that overlaps closed payroll', function () {
    [$company, $emp, $id] = fsSetup();
    lcClosedPeriod($company, $emp, '2026-02-01', '2026-02-28', 'February 2026');

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-02-20'])
        ->assertStatus(422)->assertJsonPath('error', 'settlement_salary_window_invalid');
    expect(FinalSettlement::withoutGlobalScopes()->count())->toBe(0);
});

it('settles accrued leave only for company-designated payable leave types using the leave balance', function () {
    [$company, $emp, $id] = fsSetup();
    $annual = LeaveType::factory()->create(['company_id' => $company->id]);
    $sick = LeaveType::factory()->create(['company_id' => $company->id]);
    foreach ([$annual, $sick] as $type) {
        LeaveBalanceAccount::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'employee_id' => $emp->id, 'leave_type_id' => $type->id,
            'period_year' => 2026, 'opening_days' => 0, 'entitlement_days' => 5, 'earned_days' => 0, 'carried_days' => 0,
            'used_days' => 0, 'reserved_days' => 0, 'adjustment_days' => 0, 'available_days' => 5,
        ]);
    }
    $this->putJson(lcUrl($company, 'termination-leave-types'), ['leave_type_ids' => [$annual->id]])->assertOk();

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    $leave = fsLines($id, 'accrued_leave');
    expect($leave)->toHaveCount(1)
        ->and($leave->first()->amount)->toBe('166.67')
        ->and($leave->first()->source_type)->toBe('leave_balance_account');
});

it('pays only overtime that payroll considers payable, never raw attendance time', function () {
    [$company, $emp, $id] = fsSetup();
    $assignment = OvertimeAssignment::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id]);
    OvertimeResult::factory()->approvedForPayroll()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'overtime_assignment_id' => $assignment->id, 'date' => '2026-03-05']);
    $other = OvertimeAssignment::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id]);
    OvertimeResult::factory()->pendingHoursApproval()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'overtime_assignment_id' => $other->id, 'date' => '2026-03-06']);

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    $overtime = fsLines($id, 'overtime');
    expect($overtime)->toHaveCount(1)->and((float) $overtime->first()->amount)->toBeGreaterThan(0);
});

it('apportions company payroll components over the settlement window', function () {
    [$company, , $id] = fsSetup();
    PayrollComponent::factory()->create(['company_id' => $company->id, 'category' => 'allowance', 'fixed_amount' => 300]);

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    expect(fsLines($id, 'allowance')->first()->amount)->toBe('100.00'); // 300 x 10/30
});

it('nets advances, loans and liabilities from the existing liability register with the company classification', function () {
    [$company, $emp, $id] = fsSetup();
    $advance = FinancialRequestType::factory()->create(['company_id' => $company->id, 'code' => 'advance']);
    $loan = FinancialRequestType::factory()->create(['company_id' => $company->id, 'code' => 'loan']);
    TerminationLiabilityCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'financial_request_type_id' => $advance->id, 'category' => 'advance']);
    TerminationLiabilityCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'financial_request_type_id' => $loan->id, 'category' => 'loan']);

    foreach ([[$advance, 50], [$loan, 120]] as [$type, $remaining]) {
        $request = FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'financial_request_type_id' => $type->id]);
        Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'source_id' => $request->id, 'original_amount' => 200, 'paid_amount' => 200 - $remaining, 'remaining_amount' => $remaining]);
    }
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'source_type' => 'manual', 'source_id' => 1, 'original_amount' => 30, 'remaining_amount' => 30, 'paid_amount' => 0]);
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'status' => 'closed', 'remaining_amount' => 0, 'paid_amount' => 100, 'original_amount' => 100]);

    $response = tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    expect(fsLines($id, 'advance')->first()->amount)->toBe('50.00')
        ->and(fsLines($id, 'loan')->first()->amount)->toBe('120.00')
        ->and(fsLines($id, 'liability')->first()->amount)->toBe('30.00');
    $response->assertJsonPath('data.total_deductions', '200.00')->assertJsonPath('data.net_amount', '133.33');
});

it('reports a shortfall instead of a negative payment when deductions exceed dues', function () {
    [$company, $emp, $id] = fsSetup();
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'source_type' => 'manual', 'original_amount' => 1200, 'remaining_amount' => 1200]);

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk()
        ->assertJsonPath('data.net_amount', '-866.67')->assertJsonPath('data.payable_amount', '0.00')->assertJsonPath('data.shortfall_amount', '866.67');
});

it('accepts manual dues and deductions from an authorised user and keeps them traceable', function () {
    [$company, , $id] = fsSetup();

    tmPost($company, "terminations/{$id}/settlement/calculate", [
        'salary_from_date' => '2026-03-01',
        'manual_lines' => [
            ['category' => 'other_due', 'description' => 'Referral bonus', 'amount' => '75.50', 'reason' => 'Agreed referral bonus per HR note.'],
            ['category' => 'other_deduction', 'description' => 'Damaged equipment', 'amount' => '25', 'reason' => 'Damage report signed by employee.'],
        ],
    ])->assertOk()->assertJsonPath('data.net_amount', '383.83');

    $manual = fsLines($id)->where('is_manual', true);
    expect($manual)->toHaveCount(2)->and($manual->first()->created_by_user_id)->not->toBeNull()
        ->and($manual->first()->basis)->toContain('Agreed referral bonus per HR note.');

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01', 'manual_lines' => [['category' => 'salary', 'description' => 'x', 'amount' => 5, 'reason' => 'Not a documented manual category.']]])
        ->assertStatus(422); // only documented manual categories
});

it('turns clearance obligations settled by deduction into asset deductions', function () {
    $company = Company::factory()->create();
    $emp = lcEmployee($company);
    tmActor($company);
    tmDefinition($company, 'laptop');
    $id = tmCreate($company, $emp, tmReason($company));
    tmDrive($company, $id, 'clearance');
    $item = $this->getJson(lcUrl($company, "terminations/{$id}/clearance-items"))->json('data.0.id');
    tmPost($company, "clearance-items/{$item}/resolve", ['status' => 'deducted', 'deduction_amount' => '80', 'deduction_currency' => 'USD'])->assertOk();
    tmPost($company, "terminations/{$id}/complete-clearance")->assertOk();

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk()->assertJsonPath('data.net_amount', '253.33');

    expect(fsLines($id, 'asset')->first()->source_type)->toBe('clearance_item');
});

it('fails atomically when a foreign-currency amount has no exchange rate', function () {
    [$company, $emp, $id] = fsSetup();
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'source_type' => 'manual', 'currency' => 'EUR', 'original_amount' => 100, 'remaining_amount' => 100]);

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertStatus(422);

    expect(FinalSettlement::withoutGlobalScopes()->count())->toBe(0)->and(FinalSettlementLine::withoutGlobalScopes()->count())->toBe(0);
});

it('is reproducible: recalculating the same data gives identical totals, and earlier versions are kept', function () {
    [$company, , $id] = fsSetup();

    $first = tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk()->json('data');
    $second = tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk()->json('data');

    expect($second['net_amount'])->toBe($first['net_amount'])->and($second['total_dues'])->toBe($first['total_dues']);
    expect($second['calculation_version'])->toBe(2);

    $all = $this->getJson(lcUrl($company, "terminations/{$id}/settlement/history"))->assertOk()->json('data');
    expect(collect($all)->pluck('calculation_version')->unique()->values()->all())->toBe([1, 2]);
    expect(FinalSettlement::withoutGlobalScopes()->count())->toBe(1); // never a duplicate settlement
});

it('walks HR review, finance review, management review and approval, recording each reviewer', function () {
    [$company, , $id] = fsSetup();
    $user = auth()->user();
    tmSettle($company, $id, 'approved');

    $settlement = FinalSettlement::withoutGlobalScopes()->where('termination_case_id', $id)->first();
    expect($settlement->status->value)->toBe('approved')
        ->and($settlement->hr_reviewed_by_user_id)->toBe($user->id)
        ->and($settlement->finance_reviewed_by_user_id)->toBe($user->id)
        ->and($settlement->approved_by_user_id)->toBe($user->id);
});

it('cannot skip review steps', function () {
    [$company, , $id] = fsSetup();
    tmSettle($company, $id, 'calculated');

    tmPost($company, "terminations/{$id}/settlement/management-approve")->assertStatus(409)->assertJsonPath('error', 'termination_invalid_transition');
    tmPost($company, "terminations/{$id}/settlement/hr-approve")->assertStatus(409);
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'X'])->assertStatus(409);
});

it('returns a settlement for recalculation and only then allows recalculating', function () {
    [$company, , $id] = fsSetup();
    tmSettle($company, $id, 'hr_review');

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])
        ->assertStatus(409)->assertJsonPath('error', 'settlement_not_recalculable');

    tmPost($company, "terminations/{$id}/settlement/return")->assertStatus(422); // reason required
    tmPost($company, "terminations/{$id}/settlement/return", ['reason' => 'Wrong leave balance'])->assertOk()->assertJsonPath('data.status', 'calculated');
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk()->assertJsonPath('data.calculation_version', 2);
});

it('rejecting the settlement ends the case without deleting anything', function () {
    [$company, $emp, $id] = fsSetup();
    tmSettle($company, $id, 'finance_review');

    tmPost($company, "terminations/{$id}/settlement/reject", ['reason' => 'Disputed'])->assertOk()->assertJsonPath('data.status', 'rejected');

    expect(TerminationCase::withoutGlobalScopes()->find($id)->status->value)->toBe('rejected');
    expect(FinalSettlement::withoutGlobalScopes()->count())->toBe(1);
    expect($emp->refresh()->status)->not->toBe('resigned');
});

it('records payment with its reference and refuses a missing reference', function () {
    [$company, , $id] = fsSetup();
    tmSettle($company, $id, 'approved');

    tmPost($company, "terminations/{$id}/settlement/pay")->assertStatus(422);
    $paid = tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'WIRE-77'])->assertOk()->json('data');

    expect($paid['status'])->toBe('paid')->and($paid['payment_reference'])->toBe('WIRE-77')->and($paid['paid_at'])->not->toBeNull();
});

it('protects a paid or closed settlement from recalculation and cancellation', function () {
    [$company, , $id] = fsSetup();
    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'P'])->assertOk();

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertStatus(409);
    tmPost($company, "terminations/{$id}/cancel")->assertStatus(409)->assertJsonPath('error', 'settlement_already_paid');

    tmPost($company, "terminations/{$id}/close")->assertOk();
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertStatus(409);
    tmPost($company, "terminations/{$id}/settlement/return", ['reason' => 'x'])->assertStatus(409);
    tmPost($company, "terminations/{$id}/cancel")->assertStatus(409);
});

it('closes a recovered liability in the Phase 11 register when the termination closes, exactly once', function () {
    [$company, $emp, $id] = fsSetup();
    $type = FinancialRequestType::factory()->create(['company_id' => $company->id]);
    $request = FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'financial_request_type_id' => $type->id]);
    $liability = Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'source_id' => $request->id, 'original_amount' => 200, 'paid_amount' => 0, 'remaining_amount' => 200]);

    tmSettle($company, $id, 'approved'); // dues 333.33 cover the 200 liability
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'LQ'])->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertOk();

    $liability->refresh();
    expect($liability->status->value)->toBe('closed')->and($liability->remaining_amount)->toBe('0.00')->and($liability->paid_amount)->toBe('200.00')->and($liability->closed_at)->not->toBeNull();
    expect(TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->where('event_type', 'liability_settled')->count())->toBe(1);

    tmPost($company, "terminations/{$id}/close")->assertStatus(409);
    expect(TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->where('event_type', 'liability_settled')->count())->toBe(1);
});

it('leaves the liability register untouched when the settlement does not cover its deductions', function () {
    [$company, $emp, $id] = fsSetup();
    $liability = Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'source_type' => 'manual', 'original_amount' => 1200, 'remaining_amount' => 1200]);

    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'SF'])->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertOk();

    expect($liability->fresh()->status->value)->toBe('active')->and($liability->fresh()->remaining_amount)->toBe('1200.00');
    expect(TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->where('event_type', 'liabilities_left_open')->exists())->toBeTrue();
});

it('does not block closure on a liability the settlement itself recovers, even with the opt-in on', function () {
    [$company, $emp, $id] = fsSetup();
    $this->putJson(lcUrl($company, 'termination-settings'), ['block_on_outstanding_liabilities' => true])->assertOk();
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $emp->id, 'source_type' => 'manual', 'original_amount' => 100, 'remaining_amount' => 100]);

    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'OK'])->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertOk();
});
