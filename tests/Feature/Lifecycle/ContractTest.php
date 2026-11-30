<?php

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\Contract;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/LifecycleTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function contractPayload(int $employeeId, array $overrides = []): array
{
    return $overrides + [
        'employee_id' => $employeeId,
        'contract_type' => 'fixed_term',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'salary_amount' => '1500.00',
        'salary_currency' => 'USD',
        'file_reference' => 'contracts/emp-1.pdf',
        'notes' => 'initial',
    ];
}

test('a contract can be created with salary reference, file reference and notes', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);

    $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id))
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.salary_amount', '1500.00')
        ->assertJsonPath('data.file_reference', 'contracts/emp-1.pdf')
        ->assertJsonPath('data.contract_type', 'fixed_term');

    // The contract salary is a reference only: payroll still reads employees.current_salary.
    expect($employee->fresh()->current_salary)->toBe('1000.00');
});

test('contract type is an open company vocabulary, not a fixed list', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);

    $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id, ['contract_type' => 'seasonal_harvest']))
        ->assertStatus(201)->assertJsonPath('data.contract_type', 'seasonal_harvest');
});

test('a contract end date before its start date is rejected', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);

    $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id, ['start_date' => '2026-06-01', 'end_date' => '2026-05-01']))
        ->assertStatus(422);
});

test('an active contract may be amended in non-identity fields only', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);
    $contract = Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);

    $this->patchJson(lcUrl($company, "contracts/{$contract->id}"), [
        'notes' => 'extended by agreement',
        'end_date' => '2027-03-31',
        // identity fields are ignored, not applied
        'contract_type' => 'permanent',
        'start_date' => '2020-01-01',
    ])->assertStatus(200)->assertJsonPath('data.notes', 'extended by agreement');

    $fresh = $contract->fresh();
    expect($fresh->end_date->toDateString())->toBe('2027-03-31')
        ->and($fresh->contract_type)->toBe('fixed_term')
        ->and($fresh->start_date->toDateString())->toBe('2026-01-01');
});

test('an amendment may not move the end date before the start date', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $contract = Contract::factory()->create(['company_id' => $company->id]);

    $this->patchJson(lcUrl($company, "contracts/{$contract->id}"), ['end_date' => '2025-12-31'])->assertStatus(422);
});

test('an employee can hold multiple historical contracts but two active ones may not overlap', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);

    Contract::factory()->create([
        'company_id' => $company->id, 'employee_id' => $employee->id,
        'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'status' => 'expired',
    ]);

    $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id))->assertStatus(201);

    $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id, ['start_date' => '2026-06-01', 'end_date' => '2027-06-01']))
        ->assertStatus(409)->assertJsonPath('error', 'contract_overlap');

    expect(Contract::where('employee_id', $employee->id)->count())->toBe(2);
});

test('an open-ended active contract blocks a later overlapping active contract', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);
    Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-01-01', 'end_date' => null]);

    $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id, ['start_date' => '2030-01-01', 'end_date' => null]))
        ->assertStatus(409)->assertJsonPath('error', 'contract_overlap');
});

test('replacing a contract preserves the old one as replaced history and links the successor', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);
    $old = Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

    $response = $this->postJson(lcUrl($company, "contracts/{$old->id}/replace"), [
        'contract_type' => 'permanent',
        'start_date' => '2026-04-01',
        'end_date' => null,
        'salary_amount' => '1800.00',
        'salary_currency' => 'USD',
    ])->assertStatus(201)->assertJsonPath('data.status', 'active');

    $old = $old->fresh();
    expect($old->status->value)->toBe('replaced')
        ->and($old->end_date->toDateString())->toBe('2026-03-31')
        ->and($old->replaced_by_contract_id)->toBe($response->json('data.id'))
        ->and(Contract::where('employee_id', $employee->id)->count())->toBe(2);

    // A replaced contract is history: no further amendment or replacement.
    $this->patchJson(lcUrl($company, "contracts/{$old->id}"), ['notes' => 'x'])->assertStatus(409)->assertJsonPath('error', 'contract_not_active');
    $this->postJson(lcUrl($company, "contracts/{$old->id}/replace"), ['contract_type' => 'x', 'start_date' => '2026-09-01'])->assertStatus(409);
});

test('a contract can only be expired after its end date has passed and is then kept as history', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $ended = Contract::factory()->create(['company_id' => $company->id, 'start_date' => '2025-01-01', 'end_date' => '2026-02-28']);
    $running = Contract::factory()->create(['company_id' => $company->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

    $this->postJson(lcUrl($company, "contracts/{$running->id}/expire"))->assertStatus(409)->assertJsonPath('error', 'contract_not_expirable');
    $this->postJson(lcUrl($company, "contracts/{$ended->id}/expire"))->assertStatus(200)->assertJsonPath('data.status', 'expired');

    expect(Contract::find($ended->id))->not->toBeNull();
    $this->postJson(lcUrl($company, "contracts/{$ended->id}/expire"))->assertStatus(409)->assertJsonPath('error', 'contract_not_active');
});

test('the expiry sweep is idempotent and only touches this company\'s due active contracts', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $due = Contract::factory()->create(['company_id' => $company->id, 'start_date' => '2025-01-01', 'end_date' => '2026-01-31']);
    $notDue = Contract::factory()->create(['company_id' => $company->id]);
    $openEnded = Contract::factory()->create(['company_id' => $company->id, 'end_date' => null]);
    $foreignDue = Contract::factory()->create(['company_id' => $other->id, 'start_date' => '2025-01-01', 'end_date' => '2026-01-31']);

    $this->postJson(lcUrl($company, 'contracts/expire-due'))->assertStatus(200)->assertJsonPath('data.expired_count', 1);
    $this->postJson(lcUrl($company, 'contracts/expire-due'))->assertStatus(200)->assertJsonPath('data.expired_count', 0);

    expect($due->fresh()->status->value)->toBe('expired')
        ->and($notDue->fresh()->status->value)->toBe('active')
        ->and($openEnded->fresh()->status->value)->toBe('active')
        ->and($foreignDue->fresh()->status->value)->toBe('active');
});

test('expiring contracts follow the company-configured warning window and never a hard-coded one', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.manage', 'lifecycle_settings.manage']);
    $soon = Contract::factory()->create(['company_id' => $company->id, 'start_date' => '2026-01-01', 'end_date' => '2026-04-01']);
    Contract::factory()->create(['company_id' => $company->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

    // No window configured and none supplied -> nothing is reported (no invented period).
    $this->getJson(lcUrl($company, 'contracts?expiring=1'))->assertStatus(200)->assertJsonCount(0, 'data');

    $this->putJson(lcUrl($company, 'lifecycle-settings'), ['contract_expiry_warning_days' => 30])->assertStatus(200);

    $this->getJson(lcUrl($company, 'contracts?expiring=1'))->assertStatus(200)
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $soon->id);

    $this->getJson(lcUrl($company, 'contracts?expiring_within_days=400'))->assertJsonCount(2, 'data');
});

test('contract history for an employee is listed newest first with filters', function () {
    $company = Company::factory()->create();
    lcUser($company, ['contracts.view']);
    $employee = lcEmployee($company);
    $a = Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2023-01-01', 'end_date' => '2023-12-31', 'status' => 'expired']);
    $b = Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-01-01']);
    Contract::factory()->create(['company_id' => $company->id]);

    $this->getJson(lcUrl($company, "contracts?employee_id={$employee->id}"))->assertStatus(200)
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $b->id)->assertJsonPath('data.1.id', $a->id);
    $this->getJson(lcUrl($company, "contracts?employee_id={$employee->id}&status=expired"))->assertJsonCount(1, 'data');
});

test('contracts are tenant-isolated: foreign employees are rejected and foreign contracts are 404', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, ['contracts.manage', 'contracts.view']);
    $foreignEmployee = lcEmployee($other);
    $foreignContract = Contract::factory()->create(['company_id' => $other->id]);

    $this->postJson(lcUrl($company, 'contracts'), contractPayload($foreignEmployee->id))->assertStatus(422);
    $this->getJson(lcUrl($company, "contracts/{$foreignContract->id}"))->assertStatus(404);
    $this->patchJson(lcUrl($company, "contracts/{$foreignContract->id}"), ['notes' => 'x'])->assertStatus(404);
    $this->postJson(lcUrl($company, "contracts/{$foreignContract->id}/expire"))->assertStatus(404);
    $this->getJson(lcUrl($company, 'contracts'))->assertJsonCount(0, 'data');
});

test('a client-supplied company_id is ignored; the route company is authoritative', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, ['contracts.manage']);
    $employee = lcEmployee($company);

    $response = $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id, ['company_id' => $other->id]))->assertStatus(201);

    expect(Contract::find($response->json('data.id'))->company_id)->toBe($company->id);
});

test('contracts require authentication and the matching permission', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    $contract = Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);

    $this->getJson(lcUrl($company, 'contracts'))->assertStatus(401);

    lcUser($company, ['contracts.view']);
    $this->getJson(lcUrl($company, 'contracts'))->assertStatus(200);
    $this->postJson(lcUrl($company, 'contracts'), contractPayload($employee->id))->assertStatus(403);
    $this->patchJson(lcUrl($company, "contracts/{$contract->id}"), ['notes' => 'x'])->assertStatus(403);
    $this->postJson(lcUrl($company, 'contracts/expire-due'))->assertStatus(403);

    lcUser($company, []);
    $this->getJson(lcUrl($company, 'contracts'))->assertStatus(403);
});

test('a user of another company cannot use this company\'s contracts even with the permission', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    Contract::factory()->create(['company_id' => $company->id]);
    lcUser($other, ['contracts.view', 'contracts.manage']);

    $this->getJson(lcUrl($company, 'contracts'))->assertStatus(403);
});
