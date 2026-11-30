<?php

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Termination\Models\TerminationOpenRequestConflict;
use App\Events\TerminationLifecycleEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

it('manages company-defined termination reasons and rejects duplicate codes', function () {
    $company = Company::factory()->create();
    tmActor($company);

    $created = tmPost($company, 'termination-reasons', ['code' => 'end_of_probation', 'name' => 'End of probation', 'final_employee_status' => 'terminated'])->assertCreated();
    tmPost($company, 'termination-reasons', ['code' => 'end_of_probation', 'name' => 'Dup'])->assertStatus(422);
    tmPost($company, 'termination-reasons', ['code' => 'bad', 'name' => 'Bad', 'final_employee_status' => 'deleted'])->assertStatus(422);

    $this->putJson(lcUrl($company, 'termination-reasons/'.$created->json('data.id')), ['code' => 'end_of_probation', 'name' => 'Probation ended', 'is_active' => false])
        ->assertOk()->assertJsonPath('data.is_active', false);
    expect($this->getJson(lcUrl($company, 'termination-reasons'))->json('data'))->toHaveCount(1);
});

it('manages clearance item definitions per company', function () {
    $company = Company::factory()->create();
    tmActor($company);

    tmPost($company, 'clearance-item-definitions', ['code' => 'assets', 'name' => 'Return assets', 'category' => 'assets', 'is_required' => true])->assertCreated()->assertJsonPath('data.is_required', true);
    tmPost($company, 'clearance-item-definitions', ['code' => 'assets', 'name' => 'Dup'])->assertStatus(422);

    $other = Company::factory()->create();
    tmActor($other);
    expect($this->getJson(lcUrl($other, 'clearance-item-definitions'))->json('data'))->toBe([]);
});

it('defaults every blocking policy to off and lets the company opt in', function () {
    $company = Company::factory()->create();
    tmActor($company);

    $this->getJson(lcUrl($company, 'termination-settings'))->assertOk()->assertJsonPath('data.block_on_outstanding_liabilities', false);
    $this->putJson(lcUrl($company, 'termination-settings'), ['block_on_outstanding_liabilities' => true])->assertOk()->assertJsonPath('data.block_on_outstanding_liabilities', true);
});

it('stores the company classification of financial request types for settlements', function () {
    $company = Company::factory()->create();
    tmActor($company);
    $type = FinancialRequestType::factory()->create(['company_id' => $company->id]);

    $this->putJson(lcUrl($company, 'termination-liability-categories'), ['categories' => [['financial_request_type_id' => $type->id, 'category' => 'advance']]])
        ->assertOk()->assertJsonPath('data.categories.0.category', 'advance');
    $this->putJson(lcUrl($company, 'termination-liability-categories'), ['categories' => [['financial_request_type_id' => $type->id, 'category' => 'salary']]])->assertStatus(422);
});

it('raises channel-agnostic domain events for the documented lifecycle moments, after commit', function () {
    Event::fake([TerminationLifecycleEvent::class]);
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved');
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'E1'])->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertOk();

    foreach (['termination.submitted', 'termination.clearance_pending', 'settlement.ready_for_review', 'settlement.approved', 'settlement.paid', 'termination.closed'] as $type) {
        Event::assertDispatched(TerminationLifecycleEvent::class, fn ($e) => $e->type === $type && $e->companyId === $company->id && $e->terminationCaseId === $id);
    }
});

it('raises a settlement.blocked event when a block stops payment', function () {
    Event::fake([TerminationLifecycleEvent::class]);
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'approved');
    TerminationOpenRequestConflict::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'termination_case_id' => $id, 'request_type' => 'leave_request', 'request_id' => 9,
        'status_at_detection' => 'pending', 'detected_at' => now(),
    ]);

    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'E2'])->assertStatus(409);

    Event::assertDispatched(TerminationLifecycleEvent::class, fn ($e) => $e->type === 'settlement.blocked');
});
