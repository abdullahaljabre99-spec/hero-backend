<?php

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationCaseEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

it('runs the full happy path: submit, clearance, settlement, payment, close and final employee state', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $reason = tmReason($company);
    tmDefinition($company, 'laptop');
    tmActor($company);

    $id = tmCreate($company, $employee, $reason);
    tmDrive($company, $id, 'clearance');

    $item = $this->getJson(lcUrl($company, "terminations/{$id}/clearance-items"))->assertOk()->json('data.0.id');
    tmPost($company, "clearance-items/{$item}/resolve", ['status' => 'cleared'])->assertOk();
    tmPost($company, "terminations/{$id}/complete-clearance")->assertOk()->assertJsonPath('data.status', 'settlement');

    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'BANK-001'])->assertOk()->assertJsonPath('data.status', 'paid');
    tmPost($company, "terminations/{$id}/close")->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.final_employee_status', 'resigned');

    $employee->refresh();
    expect($employee->status)->toBe('resigned')->and($employee->termination_date->toDateString())->toBe('2026-03-10');
    expect($employee->exists)->toBeTrue();
    expect(TerminationCase::withoutGlobalScopes()->count())->toBe(1); // never deleted

    $events = TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->pluck('event_type')->all();
    expect($events)->toContain('created', 'clearance_started', 'clearance_completed', 'settlement_calculated', 'settlement_paid', 'termination_closed');
});

it('supports each documented reason as company data, including a custom one', function (string $code, string $final) {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);

    $reason = tmReason($company, $code, $final);
    $id = tmCreate($company, $employee, $reason);

    $this->getJson(lcUrl($company, "terminations/{$id}"))->assertOk()->assertJsonPath('data.reason.code', $code)->assertJsonPath('data.reason.final_employee_status', $final);
})->with([['resignation', 'resigned'], ['termination', 'terminated'], ['contract_expiry', 'terminated'], ['retirement', 'inactive'], ['mutual_agreement', 'terminated']]);

it('applies the reason final status when closing', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company, 'retirement', 'inactive'));
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'R1'])->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertOk();

    expect($employee->refresh()->status)->toBe('inactive');
});

it('ends the active contract by status without rewriting its dates and links it to the case', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $reason = tmReason($company, 'contract_expiry', 'terminated');
    tmActor($company);

    $contract = Contract::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'contract_type' => 'fixed_term',
        'start_date' => '2025-03-11', 'end_date' => '2026-03-10', 'salary_amount' => '1000.00', 'salary_currency' => 'USD',
        'status' => ContractStatus::Active,
    ]);

    $id = tmCreate($company, $employee, $reason);
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'C1'])->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertOk();

    $contract->refresh();
    expect($contract->status)->toBe(ContractStatus::Expired)
        ->and($contract->end_date->toDateString())->toBe('2026-03-10')
        ->and($contract->terminated_by_case_id)->toBe($id);
});

it('rejects invalid transitions and cannot skip stages', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));

    tmPost($company, "terminations/{$id}/start-clearance")->assertStatus(409)->assertJsonPath('error', 'termination_invalid_transition');
    tmPost($company, "terminations/{$id}/complete-clearance")->assertStatus(409);
    tmPost($company, "terminations/{$id}/close")->assertStatus(409);

    tmPost($company, "terminations/{$id}/submit")->assertOk();
    tmPost($company, "terminations/{$id}/submit")->assertStatus(409); // already submitted
});

it('allows only one open case per employee and a new one after a terminal state', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $reason = tmReason($company);
    tmActor($company);

    $first = tmCreate($company, $employee, $reason);
    tmPost($company, 'terminations', ['employee_id' => $employee->id, 'termination_reason_id' => $reason->id, 'effective_date' => '2026-03-12'])
        ->assertStatus(409)->assertJsonPath('error', 'termination_open_case_exists');

    tmPost($company, "terminations/{$first}/cancel", ['reason' => 'changed mind'])->assertOk()->assertJsonPath('data.status', 'cancelled');

    $second = tmCreate($company, $employee, $reason);
    expect($second)->not->toBe($first);
    expect(TerminationCase::withoutGlobalScopes()->count())->toBe(2); // the cancelled record is kept
});

it('rejects a case with a reason and keeps the record', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'submitted');

    tmPost($company, "terminations/{$id}/reject")->assertStatus(422); // reason required
    tmPost($company, "terminations/{$id}/reject", ['reason' => 'Not accepted'])->assertOk()->assertJsonPath('data.status', 'rejected');
    tmPost($company, "terminations/{$id}/submit")->assertStatus(409);
});

it('refuses initiating a termination for an employee who is not active or with an inactive reason', function () {
    $company = Company::factory()->create();
    $gone = lcEmployee($company, ['status' => 'terminated']);
    $employee = lcEmployee($company);
    $reason = tmReason($company);
    tmActor($company);

    tmPost($company, 'terminations', ['employee_id' => $gone->id, 'termination_reason_id' => $reason->id, 'effective_date' => '2026-03-12'])
        ->assertStatus(409)->assertJsonPath('error', 'termination_employee_not_active');

    $reason->update(['is_active' => false]);
    tmPost($company, 'terminations', ['employee_id' => $employee->id, 'termination_reason_id' => $reason->id, 'effective_date' => '2026-03-12'])
        ->assertStatus(422)->assertJsonPath('error', 'termination_reason_inactive');
});

it('rejects an effective date before the request date', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $reason = tmReason($company);
    tmActor($company);

    tmPost($company, 'terminations', ['employee_id' => $employee->id, 'termination_reason_id' => $reason->id, 'request_date' => '2026-03-10', 'effective_date' => '2026-03-01'])
        ->assertStatus(422)->assertJsonPath('error', 'termination_invalid_dates');
});

it('will not close before the effective date has been reached', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company), '2026-04-30');
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved', ['salary_from_date' => '2026-03-01']);
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'F1'])->assertOk();

    tmPost($company, "terminations/{$id}/close")->assertStatus(409)->assertJsonPath('error', 'termination_effective_date_not_reached');
    expect($employee->refresh()->status)->not->toBe('resigned');
});

it('records a manager change in the history without rewriting earlier events', function () {
    $company = Company::factory()->create();
    $manager = lcEmployee($company);
    $newManager = lcEmployee($company);
    $employee = lcEmployee($company, ['manager_id' => $manager->id]);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    $before = TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->count();

    $employee->update(['manager_id' => $newManager->id]);
    tmPost($company, "terminations/{$id}/submit")->assertOk();

    $change = TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->where('event_type', 'manager_changed')->first();
    expect($change)->not->toBeNull()
        ->and($change->previous_manager_employee_id)->toBe($manager->id)
        ->and($change->new_manager_employee_id)->toBe($newManager->id);
    expect(TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->count())->toBeGreaterThan($before);
    expect(TerminationCase::withoutGlobalScopes()->find($id)->manager_employee_id)->toBe($newManager->id);
});

it('keeps the history append-only', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    $event = TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $id)->first();

    expect(fn () => $event->update(['reason' => 'tampered']))->toThrow(LogicException::class);
    expect(fn () => $event->delete())->toThrow(LogicException::class);
});
