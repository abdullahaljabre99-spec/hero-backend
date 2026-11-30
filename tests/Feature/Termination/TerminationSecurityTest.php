<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\TerminationCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/TerminationTestHelpers.php';
require_once __DIR__.'/../Reporting/ReportingTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

it('hides company A terminations, clearance, settlements and configuration from company B', function () {
    $a = Company::factory()->create();
    $employeeA = lcEmployee($a);
    tmActor($a);
    tmDefinition($a, 'laptop');
    $reasonA = tmReason($a);
    $id = tmCreate($a, $employeeA, $reasonA);
    tmDrive($a, $id, 'clearance');
    $itemId = ClearanceItem::withoutGlobalScopes()->first()->id;

    $b = Company::factory()->create();
    tmActor($b);

    // Wrong company in the route for an A record: 404, never the record.
    $this->getJson(lcUrl($b, "terminations/{$id}"))->assertNotFound();
    $this->getJson(lcUrl($b, "terminations/{$id}/settlement"))->assertNotFound();
    $this->getJson(lcUrl($b, "terminations/{$id}/events"))->assertNotFound();
    tmPost($b, "clearance-items/{$itemId}/resolve", ['status' => 'cleared'])->assertNotFound();
    tmPost($b, "terminations/{$id}/settlement/calculate")->assertNotFound();

    // Another company's route: B's user has no rights in A (403) for every collection endpoint.
    $this->getJson(lcUrl($a, 'terminations'))->assertForbidden();
    $this->getJson(lcUrl($a, 'termination-reasons'))->assertForbidden();
    tmPost($a, "terminations/{$id}/submit")->assertForbidden();

    // B's list is empty.
    expect($this->getJson(lcUrl($b, 'terminations'))->assertOk()->json('data'))->toBe([]);
    expect(TerminationCase::withoutGlobalScopes()->find($id)->status->value)->toBe('in_clearance');
});

it('cannot reference another tenant employee or reason, and a client supplied company_id is ignored', function () {
    $a = Company::factory()->create();
    $employeeA = lcEmployee($a);
    $reasonA = tmReason($a);

    $b = Company::factory()->create();
    $employeeB = lcEmployee($b);
    $reasonB = tmReason($b);
    tmActor($b);

    tmPost($b, 'terminations', ['employee_id' => $employeeA->id, 'termination_reason_id' => $reasonB->id, 'effective_date' => '2026-03-10'])->assertNotFound();
    tmPost($b, 'terminations', ['employee_id' => $employeeB->id, 'termination_reason_id' => $reasonA->id, 'effective_date' => '2026-03-10'])->assertNotFound();

    $created = tmPost($b, 'terminations', ['employee_id' => $employeeB->id, 'termination_reason_id' => $reasonB->id, 'effective_date' => '2026-03-10', 'company_id' => $a->id])->assertCreated();
    expect(TerminationCase::withoutGlobalScopes()->find($created->json('data.id'))->company_id)->toBe($b->id);
    expect(TerminationCase::withoutGlobalScopes()->where('company_id', $a->id)->count())->toBe(0);
});

it('rejects configuration that points at another company records', function () {
    $a = Company::factory()->create();
    $typeA = DocumentType::factory()->create(['company_id' => $a->id]);
    $leaveA = LeaveType::factory()->create(['company_id' => $a->id]);

    $b = Company::factory()->create();
    tmActor($b);

    tmPost($b, 'clearance-item-definitions', ['code' => 'x', 'name' => 'X', 'required_document_type_id' => $typeA->id])->assertStatus(422);
    $this->putJson(lcUrl($b, 'termination-leave-types'), ['leave_type_ids' => [$leaveA->id]])->assertStatus(422);
});

it('requires the matching permission for every operation', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'calculated');

    tmActor($company, null, []); // authenticated but without any termination permission

    $this->getJson(lcUrl($company, 'terminations'))->assertForbidden();
    $this->getJson(lcUrl($company, "terminations/{$id}"))->assertForbidden();
    tmPost($company, 'terminations', ['employee_id' => $employee->id, 'termination_reason_id' => 1, 'effective_date' => '2026-03-10'])->assertForbidden();
    foreach (['submit', 'start-clearance', 'complete-clearance', 'reject', 'cancel', 'close'] as $op) {
        tmPost($company, "terminations/{$id}/{$op}", ['reason' => 'x'])->assertForbidden();
    }
    foreach (['calculate', 'submit-for-review', 'hr-approve', 'finance-approve', 'management-approve', 'return', 'reject', 'pay'] as $op) {
        tmPost($company, "terminations/{$id}/settlement/{$op}", ['reason' => 'x', 'payment_reference' => 'x'])->assertForbidden();
    }
    $this->putJson(lcUrl($company, 'termination-settings'), ['block_on_outstanding_liabilities' => true])->assertForbidden();
});

it('separates duties: each step needs its own permission', function () {
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company));
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'calculated');
    tmDetermineAll($company, $id);

    // review-only user: can move through review steps, cannot give the management approval, pay or close.
    tmActor($company, null, ['terminations.review']);
    tmPost($company, "terminations/{$id}/settlement/submit-for-review")->assertOk();
    tmPost($company, "terminations/{$id}/settlement/hr-approve")->assertOk();
    tmPost($company, "terminations/{$id}/settlement/finance-approve")->assertOk();
    tmPost($company, "terminations/{$id}/settlement/management-approve")->assertForbidden();
    tmPost($company, "terminations/{$id}/settlement/return", ['reason' => 'x'])->assertForbidden(); // management-stage decision needs approve
    tmPost($company, "terminations/{$id}/settlement/calculate")->assertForbidden();

    // approve-only user: can approve but cannot review, pay or close.
    tmActor($company, null, ['terminations.approve']);
    tmPost($company, "terminations/{$id}/settlement/hr-approve")->assertForbidden();
    tmPost($company, "terminations/{$id}/settlement/management-approve")->assertOk();
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'x'])->assertForbidden();
    tmPost($company, "terminations/{$id}/close")->assertForbidden();

    // payment-only: can pay, cannot close.
    tmActor($company, null, ['terminations.payment']);
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'S1'])->assertOk();
    tmPost($company, "terminations/{$id}/close")->assertForbidden();

    // close-only: can close.
    tmActor($company, null, ['terminations.close']);
    tmPost($company, "terminations/{$id}/close")->assertOk();
});

it('limits managers to current direct reports for listing, actions, and initiation', function () {
    $company = Company::factory()->create();
    $manager = rpEmployee($company);
    $direct = rpEmployee($company, ['manager_id' => $manager->id]);
    $peer = rpEmployee($company);
    $former = rpEmployee($company, ['manager_id' => $manager->id]);
    $reason = tmReason($company);
    tmActor($company);

    $directCase = tmCreate($company, $direct, $reason);
    $peerCase = tmCreate($company, $peer, $reason);
    $formerCase = tmCreate($company, $former, $reason);
    tmDrive($company, $directCase, 'submitted');
    tmDrive($company, $peerCase, 'submitted');
    $former->update(['status' => 'terminated', 'termination_date' => '2026-03-10']);

    rpUser($company, [
        'terminations.view' => [['employees_under_manager', $manager->id]],
        'terminations.manage' => [['employees_under_manager', $manager->id]],
        'terminations.clearance' => [['employees_under_manager', $manager->id]],
        Permission::DIRECT_REPORTS_SCOPE => [['employees_under_manager', $manager->id]],
    ], $manager);

    $listed = $this->getJson(lcUrl($company, 'terminations'))->assertOk()->json('data');
    expect(array_map('intval', array_column($listed, 'id')))->toBe([$directCase]);

    $this->getJson(lcUrl($company, "terminations/{$peerCase}"))->assertForbidden();
    $this->getJson(lcUrl($company, "terminations/{$formerCase}"))->assertForbidden();
    tmPost($company, "terminations/{$directCase}/start-clearance")->assertOk();
    tmPost($company, "terminations/{$peerCase}/start-clearance")->assertForbidden();
    tmPost($company, 'terminations', [
        'employee_id' => $peer->id,
        'termination_reason_id' => $reason->id,
        'effective_date' => '2026-03-12',
    ])->assertForbidden();
});

it('prevents an employee from terminating or approving their own termination', function () {
    $company = Company::factory()->create();
    $self = lcEmployee($company);
    $reason = tmReason($company);
    $other = lcEmployee($company);

    tmActor($company, $self);
    tmPost($company, 'terminations', ['employee_id' => $self->id, 'termination_reason_id' => $reason->id, 'effective_date' => '2026-03-10'])
        ->assertStatus(403)->assertJsonPath('error', 'termination_self_action');
    expect(TerminationCase::withoutGlobalScopes()->count())->toBe(0);

    // A case created by someone else: the subject can view but not act, even with every permission.
    tmActor($company, $other);
    $id = tmCreate($company, $self, $reason);
    tmDrive($company, $id, 'settlement');
    tmSettle($company, $id, 'management_review');

    tmActor($company, $self);
    $this->getJson(lcUrl($company, "terminations/{$id}"))->assertOk();
    tmPost($company, "terminations/{$id}/settlement/management-approve")->assertForbidden();
    tmPost($company, "terminations/{$id}/settlement/hr-approve")->assertForbidden();
    tmPost($company, "terminations/{$id}/settlement/pay", ['payment_reference' => 'x'])->assertForbidden();
    tmPost($company, "terminations/{$id}/close")->assertForbidden();
    tmPost($company, "terminations/{$id}/cancel")->assertForbidden();
    tmPost($company, "terminations/{$id}/complete-clearance")->assertForbidden();
});

it('requires authentication', function () {
    $company = Company::factory()->create();

    $this->getJson(lcUrl($company, 'terminations'))->assertUnauthorized();
});
