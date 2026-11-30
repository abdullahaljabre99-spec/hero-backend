<?php

use App\Domain\Company\Models\Company;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\FinalSettlementLine;
use App\Domain\Termination\Models\SettlementEntitlementDecision;
use App\Domain\Termination\Models\TerminationCaseEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

function entSetup(array $employee = []): array
{
    $company = Company::factory()->create();
    $emp = lcEmployee($company, $employee);
    tmActor($company);
    $id = tmCreate($company, $emp, tmReason($company));
    tmDrive($company, $id, 'settlement');

    return [$company, $emp, $id];
}

function entLines(int $caseId)
{
    $settlement = FinalSettlement::withoutGlobalScopes()->where('termination_case_id', $caseId)->first();

    return FinalSettlementLine::withoutGlobalScopes()->where('final_settlement_id', $settlement->id)
        ->where('calculation_version', $settlement->calculation_version)->get();
}

function entUrl(Company $company, int $id, string $suffix = ''): string
{
    return lcUrl($company, "terminations/{$id}/settlement/entitlements{$suffix}");
}

function entDecide(Company $company, int $id, string $code, string $outcome = 'not_applicable', ?string $reason = 'Decided not applicable for this case.')
{
    return test()->putJson(entUrl($company, $id, "/{$code}"), ['outcome' => $outcome, 'reason' => $reason]);
}

it('refuses to submit a settlement for review while a mandatory entitlement has no decision, and never reads it as zero', function () {
    [$company, , $id] = entSetup();
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();
    $before = FinalSettlement::withoutGlobalScopes()->where('termination_case_id', $id)->first()->only(['net_amount', 'total_dues', 'total_deductions']);

    $response = tmPost($company, "terminations/{$id}/settlement/submit-for-review")->assertStatus(422)->assertJsonPath('error', 'entitlements_unresolved');
    expect(collect($response->json('blockers'))->pluck('code')->all())->toBe(['end_of_service_benefit', 'notice_pay']);

    $settlement = FinalSettlement::withoutGlobalScopes()->where('termination_case_id', $id)->first();
    expect($settlement->status->value)->toBe('calculated')
        ->and($settlement->only(['net_amount', 'total_dues', 'total_deductions']))->toEqual($before)
        ->and(entLines($id)->whereIn('entitlement_code', ['end_of_service_benefit', 'notice_pay']))->toBeEmpty();
});

it('records who decided what and when, in the case history and the audit trail', function () {
    [$company, , $id] = entSetup();
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    entDecide($company, $id, 'notice_pay')->assertOk()->assertJsonPath('data.outcome', 'not_applicable');

    $decision = SettlementEntitlementDecision::withoutGlobalScopes()->firstOrFail();
    expect($decision->decided_by_user_id)->not->toBeNull()->and($decision->decided_at)->not->toBeNull()->and($decision->reason)->toContain('not applicable');
    expect(TerminationCaseEvent::withoutGlobalScopes()->where('event_type', 'settlement_entitlement_decided')->count())->toBe(1);
    $this->assertDatabaseHas('audit_logs', ['operation' => 'termination.settlement_entitlement_decided']);

    $this->getJson(entUrl($company, $id))->assertOk()
        ->assertJsonPath('data.entitlements.0.state', 'undecided')   // end_of_service_benefit still open
        ->assertJsonPath('data.entitlements.1.state', 'decided');
});

it('requires a real reason for "not applicable" and a supporting manual line for "included"', function () {
    [$company, , $id] = entSetup();
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    entDecide($company, $id, 'notice_pay', 'not_applicable', 'short')->assertStatus(422)->assertJsonPath('error', 'entitlement_reason_required');
    entDecide($company, $id, 'notice_pay', 'not_applicable', null)->assertStatus(422);
    entDecide($company, $id, 'notice_pay', 'included', null)->assertStatus(422)->assertJsonPath('error', 'entitlement_line_missing');
    entDecide($company, $id, 'not_a_required_code')->assertStatus(422)->assertJsonPath('error', 'entitlement_unknown');
    expect(SettlementEntitlementDecision::withoutGlobalScopes()->count())->toBe(0);
});

it('an included entitlement carries an attributed manual amount and the settlement then proceeds to payment and closure exactly once', function () {
    [$company, $emp, $id] = entSetup();

    tmPost($company, "terminations/{$id}/settlement/calculate", [
        'salary_from_date' => '2026-03-01',
        'manual_lines' => [['category' => 'other_due', 'description' => 'End-of-service benefit', 'amount' => '1000', 'reason' => 'Amount approved by the owner per company policy memo 12.', 'entitlement_code' => 'end_of_service_benefit']],
    ])->assertOk();

    $line = entLines($id)->firstWhere('entitlement_code', 'end_of_service_benefit');
    expect($line->is_manual)->toBeTrue()->and($line->created_by_user_id)->not->toBeNull()->and($line->basis)->toContain('company policy memo 12');

    entDecide($company, $id, 'end_of_service_benefit', 'included', null)->assertOk();
    entDecide($company, $id, 'notice_pay')->assertOk();

    foreach (['submit-for-review', 'hr-approve', 'finance-approve', 'management-approve'] as $step) {
        tmPost($company, "terminations/{$id}/settlement/{$step}")->assertOk();
    }
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'BANK-77'])->assertOk()->assertJsonPath('data.status', 'paid');

    // No second payment, no recalculation, no change of decisions after payment/closure.
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'BANK-78'])->assertStatus(409);
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertStatus(409);
    entDecide($company, $id, 'notice_pay', 'not_applicable', 'Changing my mind after payment.')->assertStatus(409)->assertJsonPath('error', 'settlement_locked');
    tmPost($company, "terminations/{$id}/close")->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertStatus(409);

    expect(FinalSettlement::withoutGlobalScopes()->where('termination_case_id', $id)->count())->toBe(1)
        ->and(FinalSettlement::withoutGlobalScopes()->first()->payment_reference)->toBe('BANK-77');
});

it('an included decision stops being valid if a recalculation drops its manual line, and blocks again', function () {
    [$company, , $id] = entSetup();
    $manual = [['category' => 'other_due', 'description' => 'EOSB', 'amount' => '500', 'reason' => 'Amount approved by the owner, memo 3.', 'entitlement_code' => 'end_of_service_benefit']];
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01', 'manual_lines' => $manual])->assertOk();
    entDecide($company, $id, 'end_of_service_benefit', 'included', null)->assertOk();
    entDecide($company, $id, 'notice_pay')->assertOk();

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk(); // line dropped

    $response = tmPost($company, "terminations/{$id}/settlement/submit-for-review")->assertStatus(422)->assertJsonPath('error', 'entitlements_unresolved');
    expect($response->json('blockers.0.code'))->toBe('end_of_service_benefit');
});

it('manual amounts need their own permission, a reason, and a documented category', function () {
    [$company, , $id] = entSetup();
    $line = ['category' => 'other_due', 'description' => 'Bonus', 'amount' => '10', 'reason' => 'Agreed in writing by management.'];

    tmActor($company, null, ['terminations.manage']);
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01', 'manual_lines' => [$line]])->assertForbidden();
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk(); // calculation itself is allowed

    tmActor($company, null, ['terminations.manage', 'terminations.manual_amounts']);
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01', 'manual_lines' => [array_diff_key($line, ['reason' => 1])]])->assertStatus(422);
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01', 'manual_lines' => [$line]])->assertOk();
});

it('only users with the determine permission can decide entitlements, and never the employee concerned', function () {
    [$company, $emp, $id] = entSetup();
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    tmActor($company, null, ['terminations.manage', 'terminations.review', 'terminations.approve', 'terminations.view']);
    entDecide($company, $id, 'notice_pay')->assertForbidden();

    tmActor($company, $emp, ['terminations.determine', 'terminations.view']);
    entDecide($company, $id, 'notice_pay')->assertForbidden(); // it is their own termination

    tmActor($company, null, ['terminations.determine']);
    entDecide($company, $id, 'notice_pay')->assertOk();
    expect(SettlementEntitlementDecision::withoutGlobalScopes()->count())->toBe(1);
});

it('another company can neither read nor decide this settlement\'s entitlements', function () {
    [$company, , $id] = entSetup();
    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();

    $other = Company::factory()->create();
    tmActor($other, null, tmPerms());

    $this->getJson(entUrl($company, $id))->assertForbidden();
    entDecide($company, $id, 'notice_pay')->assertForbidden();
    $this->getJson(entUrl($other, $id))->assertNotFound();
    $this->putJson(entUrl($other, $id, '/notice_pay'), ['outcome' => 'not_applicable', 'reason' => 'Cross-tenant attempt here.'])->assertNotFound();
    expect(SettlementEntitlementDecision::withoutGlobalScopes()->count())->toBe(0);
});

it('the company decides which entitlements are mandatory: a custom list, or an explicit empty list', function () {
    [$company, , $id] = entSetup();
    $settings = lcUrl($company, 'termination-settings');
    $this->putJson($settings, ['block_on_outstanding_liabilities' => false, 'required_entitlements' => ['housing_allowance_balance']])->assertOk();

    tmPost($company, "terminations/{$id}/settlement/calculate", ['salary_from_date' => '2026-03-01'])->assertOk();
    $response = tmPost($company, "terminations/{$id}/settlement/submit-for-review")->assertStatus(422);
    expect(collect($response->json('blockers'))->pluck('code')->all())->toBe(['housing_allowance_balance']);

    $this->putJson($settings, ['block_on_outstanding_liabilities' => false, 'required_entitlements' => []])->assertOk();
    tmPost($company, "terminations/{$id}/settlement/submit-for-review")->assertOk(); // the company explicitly declared none apply

    $this->putJson($settings, ['block_on_outstanding_liabilities' => false, 'required_entitlements' => ['Bad Code!']])->assertStatus(422);
});
