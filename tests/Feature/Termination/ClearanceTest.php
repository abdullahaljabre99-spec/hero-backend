<?php

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\ClearanceItemDefinition;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationCaseEvent;
use App\Domain\Termination\Models\TerminationOpenRequestConflict;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function clSetup(array $definitions = ['laptop' => true]): array
{
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $user = tmActor($company);
    foreach ($definitions as $code => $required) {
        tmDefinition($company, $code, $required);
    }
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'clearance');

    return [$company, $employee, $id, $user];
}

it('generates the company checklist as per-case snapshots when clearance starts', function () {
    [$company, , $id] = clSetup(['laptop' => true, 'badge' => false]);
    tmDefinition($company, 'retired_item', true)->update(['is_active' => false]);

    $items = $this->getJson(lcUrl($company, "terminations/{$id}/clearance-items"))->assertOk()->json('data');

    expect($items)->toHaveCount(2)->and(collect($items)->pluck('status')->unique()->all())->toBe(['pending']);

    // Editing the definition later never rewrites the case snapshot.
    ClearanceItemDefinition::withoutGlobalScopes()->where('code', 'laptop')->update(['name' => 'Renamed', 'is_required' => false]);
    $again = $this->getJson(lcUrl($company, "terminations/{$id}/clearance-items"))->json('data');
    expect(collect($again)->pluck('name')->all())->toContain('Laptop')->and(collect($again)->firstWhere('name', 'Laptop')['is_required'])->toBeTrue();
});

it('blocks completing clearance while a required item is unresolved, and records the block', function () {
    [$company, , $id] = clSetup();

    tmPost($company, "terminations/{$id}/complete-clearance")->assertStatus(409)
        ->assertJsonPath('error', 'termination_blocked')->assertJsonPath('blockers.0.code', 'clearance_unresolved');

    expect(TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->where('event_type', 'clearance_completion_blocked')->exists())->toBeTrue();
    expect(TerminationCase::withoutGlobalScopes()->find($id)->status->value)->toBe('in_clearance');
});

it('lets optional items stay pending but required ones must be cleared, waived, not applicable or deducted', function (string $status, array $extra) {
    [$company, , $id] = clSetup(['laptop' => true, 'badge' => false]);
    $required = ClearanceItem::withoutGlobalScopes()->where('name', 'Laptop')->first();

    tmPost($company, "clearance-items/{$required->id}/resolve", ['status' => $status, 'notes' => 'ok'] + $extra)->assertOk()->assertJsonPath('data.status', $status);
    tmPost($company, "terminations/{$id}/complete-clearance")->assertOk()->assertJsonPath('data.status', 'settlement');
})->with([
    'cleared' => ['cleared', []],
    'waived' => ['waived', []],
    'not applicable' => ['not_applicable', []],
    'deducted' => ['deducted', ['deduction_amount' => '40', 'deduction_currency' => 'USD']],
]);

it('requires a positive deduction amount to settle an item by deduction', function () {
    [$company, , $id] = clSetup();
    $item = ClearanceItem::withoutGlobalScopes()->first();

    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'deducted'])->assertStatus(422)->assertJsonPath('error', 'termination_clearance_item_invalid');
});

it('blocks closure when a required supporting document is missing, and clears once it exists', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $type = DocumentType::factory()->create(['company_id' => $company->id, 'name' => 'Handover form']);
    tmDefinition($company, 'handover', true, ['required_document_type_id' => $type->id]);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'clearance');
    $item = ClearanceItem::withoutGlobalScopes()->first();

    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'cleared'])->assertStatus(409)->assertJsonPath('error', 'termination_clearance_missing_document');

    tmPost($company, "terminations/{$id}/complete-clearance")->assertStatus(409)->assertJsonPath('blockers.0.code', 'clearance_unresolved');

    $document = EmployeeDocument::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'document_type_id' => $type->id]);
    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'cleared', 'supporting_document_id' => $document->id])->assertOk()->assertJsonPath('data.supporting_document_id', $document->id);
    tmPost($company, "terminations/{$id}/complete-clearance")->assertOk();

    // The document is withdrawn later: closure is blocked again, with the reason shown.
    tmSettle($company, $id, 'approved');
    $document->update(['status' => 'expired']);
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'D1'])->assertStatus(409)->assertJsonPath('blockers.0.code', 'clearance_missing_document');
});

it('rejects a supporting document that belongs to another employee or company', function () {
    [$company, , $id] = clSetup();
    $item = ClearanceItem::withoutGlobalScopes()->first();
    $foreign = Company::factory()->create();
    $document = EmployeeDocument::factory()->create(['company_id' => $foreign->id]);

    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'cleared', 'supporting_document_id' => $document->id])->assertStatus(422);
});

it('keeps clearance history: reopening an item appends to the history instead of erasing it', function () {
    [$company, , $id] = clSetup();
    $item = ClearanceItem::withoutGlobalScopes()->first();

    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'cleared'])->assertOk();
    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'pending', 'notes' => 'Found damage'])->assertOk()->assertJsonPath('data.status', 'pending');
    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'pending'])->assertStatus(409)->assertJsonPath('error', 'termination_clearance_item_not_resolved');

    $types = TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->where('subject_type', 'clearance_item')->orderBy('id')->pluck('event_type')->all();
    expect($types)->toBe(['clearance_item_resolved', 'clearance_item_reopened']);
});

it('supports a responsible person per item and records the assignment', function () {
    [$company, , $id, $user] = clSetup();
    $item = ClearanceItem::withoutGlobalScopes()->first();

    $this->putJson(lcUrl($company, "clearance-items/{$item->id}/responsible"), ['responsible_user_id' => $user->id])->assertOk()->assertJsonPath('data.responsible_user_id', $user->id);

    $foreignUser = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $this->putJson(lcUrl($company, "clearance-items/{$item->id}/responsible"), ['responsible_user_id' => $foreignUser->id])->assertStatus(422);

    expect(TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->where('event_type', 'clearance_responsible_assigned')->count())->toBe(1);
});

it('refuses clearance changes outside the clearance stage', function () {
    [$company, , $id] = clSetup();
    $item = ClearanceItem::withoutGlobalScopes()->first();
    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'cleared'])->assertOk();
    tmPost($company, "terminations/{$id}/complete-clearance")->assertOk();

    tmPost($company, "clearance-items/{$item->id}/resolve", ['status' => 'pending'])->assertStatus(409)->assertJsonPath('error', 'termination_clearance_not_started');
});

it('detects open requests at clearance start without touching them, and requires explicit resolution before payment', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $request = FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'submitted', 'financial_request_type_id' => FinancialRequestType::factory()->create(['company_id' => $company->id])->id]);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'settlement');

    $conflict = TerminationOpenRequestConflict::withoutGlobalScopes()->first();
    expect($conflict->request_type)->toBe('financial_request')->and($conflict->request_id)->toBe($request->id)->and($conflict->status)->toBe('open');
    expect($request->fresh()->status->value)->toBe('submitted'); // preserved, not approved/rejected/deleted

    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'O1'])->assertStatus(409)->assertJsonPath('blockers.0.code', 'open_requests_unresolved');

    // "resolved externally" is verified: the request is still open, so it is refused.
    tmPost($company, "termination-open-request-conflicts/{$conflict->id}/resolve", ['resolution' => 'resolved_externally', 'notes' => 'done'])
        ->assertStatus(409)->assertJsonPath('error', 'termination_conflict_request_still_open');

    tmPost($company, "termination-open-request-conflicts/{$conflict->id}/resolve", ['resolution' => 'acknowledged', 'notes' => 'Will be left as is'])->assertOk()->assertJsonPath('data.status', 'resolved');
    tmPost($company, "termination-open-request-conflicts/{$conflict->id}/resolve", ['resolution' => 'acknowledged', 'notes' => 'again'])->assertStatus(409);

    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'O1'])->assertOk();
    expect($request->fresh()->status->value)->toBe('submitted');
});

it('does not duplicate conflicts when detection runs twice', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'submitted', 'financial_request_type_id' => FinancialRequestType::factory()->create(['company_id' => $company->id])->id]);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'clearance');

    tmPost($company, "terminations/{$id}/open-requests/detect")->assertOk();
    tmPost($company, "terminations/{$id}/open-requests/detect")->assertOk();

    expect(TerminationOpenRequestConflict::withoutGlobalScopes()->count())->toBe(1);
});

it('blocks payment while a payroll period in review contains the employee', function () {
    [$company, $employee, $id] = (function () {
        $company = Company::factory()->create();
        $employee = lcEmployee($company);
        tmActor($company);
        $id = tmCreate($company, $employee, tmReason($company));
        tmDrive($company, $id, 'settlement');

        return [$company, $employee, $id];
    })();
    $period = PayrollPeriod::factory()->inReview()->create(['company_id' => $company->id, 'period_label' => 'March 2026', 'start_date' => '2026-03-01', 'end_date' => '2026-03-31']);
    PayrollEmployeeRecord::factory()->calculated()->create(['company_id' => $company->id, 'payroll_period_id' => $period->id, 'employee_id' => $employee->id]);
    tmSettle($company, $id, 'approved');

    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'P'])->assertStatus(409)->assertJsonPath('blockers.0.code', 'payroll_period_in_progress');

    $period->update(['status' => 'open']);
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'P'])->assertOk();
});

it('blocks while a retroactive adjustment is not yet settled in closed payroll', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'settlement');
    $closed = lcClosedPeriod($company, $employee);
    RetroactiveAdjustment::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'original_period_id' => $closed->id]);
    tmSettle($company, $id, 'approved');

    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'R'])->assertStatus(409)->assertJsonPath('blockers.0.code', 'retroactive_adjustments_unsettled');
});

it('blocks closure on outstanding liabilities only when the company opted in', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'L1'])->assertOk();
    // A liability that appears after the settlement was calculated.
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'source_type' => 'manual', 'remaining_amount' => 90, 'original_amount' => 90]);

    tmPost($company, "terminations/{$id}/close")->assertOk(); // not opted in: closes

    $other = Company::factory()->create();
    $employee2 = lcEmployee($other);
    tmActor($other);
    $this->putJson(lcUrl($other, 'termination-settings'), ['block_on_outstanding_liabilities' => true])->assertOk()->assertJsonPath('data.block_on_outstanding_liabilities', true);
    $id2 = tmCreate($other, $employee2, tmReason($other));
    tmDrive($other, $id2, 'settlement');
    tmSettle($other, $id2, 'approved');
    tmPost($other, "terminations/{$id2}/settlement/pay", ['payment_reference' => 'L2'])->assertOk();
    Liability::factory()->create(['company_id' => $other->id, 'employee_id' => $employee2->id, 'source_type' => 'manual', 'remaining_amount' => 90, 'original_amount' => 90]);

    tmPost($other, "terminations/{$id2}/close")->assertStatus(409)->assertJsonPath('blockers.0.code', 'liabilities_outstanding');
    expect($employee2->refresh()->status)->not->toBe('resigned'); // original records untouched
    expect(TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id2)->where('event_type', 'close_blocked')->exists())->toBeTrue();
});
