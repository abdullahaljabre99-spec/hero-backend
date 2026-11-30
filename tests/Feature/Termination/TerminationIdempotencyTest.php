<?php

use App\Domain\Company\Models\Company;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationCaseEvent;
use App\Domain\Termination\Models\TerminationOpenRequestConflict;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function idSetup(): array
{
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));

    return [$company, $employee, $id];
}

function idEvents(int $caseId, string $type): int
{
    return TerminationCaseEvent::withoutGlobalScopes()->where('termination_case_id', $caseId)->where('event_type', $type)->count();
}

it('cannot complete clearance twice', function () {
    [$company, , $id] = idSetup();
    tmDrive($company, $id, 'settlement');

    tmPost($company, "terminations/{$id}/complete-clearance")->assertStatus(409);
    expect(idEvents($id, 'clearance_completed'))->toBe(1);
});

it('cannot approve, pay or close twice and the effects happen exactly once', function () {
    [$company, $employee, $id] = idSetup();
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved');

    tmPost($company, "terminations/{$id}/settlement/management-approve")->assertStatus(409);

    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'ONCE'])->assertOk();
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'TWICE'])->assertStatus(409);
    expect(FinalSettlement::withoutGlobalScopes()->first()->payment_reference)->toBe('ONCE')->and(idEvents($id, 'settlement_paid'))->toBe(1);

    tmPost($company, "terminations/{$id}/close")->assertOk();
    $closedAt = TerminationCase::withoutGlobalScopes()->find($id)->closed_at;
    $terminationDate = $employee->refresh()->termination_date;

    $this->travelTo('2026-03-20');
    tmPost($company, "terminations/{$id}/close")->assertStatus(409);

    expect(idEvents($id, 'termination_closed'))->toBe(1);
    expect(TerminationCase::withoutGlobalScopes()->find($id)->closed_at->equalTo($closedAt))->toBeTrue();
    expect($employee->refresh()->termination_date->equalTo($terminationDate))->toBeTrue();
});

it('cannot submit, cancel or reject a case twice', function () {
    [$company, , $id] = idSetup();

    tmPost($company, "terminations/{$id}/submit")->assertOk();
    tmPost($company, "terminations/{$id}/submit")->assertStatus(409);
    tmPost($company, "terminations/{$id}/cancel")->assertOk();
    tmPost($company, "terminations/{$id}/cancel")->assertStatus(409);
    tmPost($company, "terminations/{$id}/reject", ['reason' => 'x'])->assertStatus(409);
    expect(idEvents($id, 'status_changed'))->toBe(2);
});

it('enforces a single settlement per case and a single open case per employee at the database level', function () {
    [$company, $employee, $id] = idSetup();
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'calculated');
    $first = FinalSettlement::withoutGlobalScopes()->first();

    expect(fn () => FinalSettlement::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'termination_case_id' => $id, 'employee_id' => $employee->id,
        'currency' => 'USD', 'salary_to_date' => '2026-03-10',
    ]))->toThrow(UniqueConstraintViolationException::class);

    expect(fn () => TerminationCase::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'termination_reason_id' => TerminationCase::withoutGlobalScopes()->find($id)->termination_reason_id,
        'effective_date' => '2026-03-12', 'open_employee_key' => $employee->id,
    ]))->toThrow(UniqueConstraintViolationException::class);

    expect(FinalSettlement::withoutGlobalScopes()->count())->toBe(1)->and($first->id)->toBe(FinalSettlement::withoutGlobalScopes()->first()->id);
});

it('does not leave half-written state when a close fails its blocking checks', function () {
    [$company, $employee, $id] = idSetup();
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'B'])->assertOk();
    TerminationOpenRequestConflict::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'termination_case_id' => $id, 'request_type' => 'leave_request', 'request_id' => 1,
        'status_at_detection' => 'pending', 'detected_at' => now(),
    ]);

    tmPost($company, "terminations/{$id}/close")->assertStatus(409)->assertJsonPath('blockers.0.code', 'open_requests_unresolved');

    expect(TerminationCase::withoutGlobalScopes()->find($id)->status->value)->toBe('settlement');
    expect(FinalSettlement::withoutGlobalScopes()->first()->status->value)->toBe('paid');
    expect($employee->refresh()->status)->not->toBe('resigned')->and($employee->termination_date)->toBeNull();
});
