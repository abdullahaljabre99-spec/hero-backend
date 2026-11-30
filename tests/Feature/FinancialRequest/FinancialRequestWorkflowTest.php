<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function finWorkflowWorld(bool $withDefinition = true): array
{
    $company = Company::factory()->create();
    $manager = Employee::factory()->for($company)->create(['status' => 'active']);
    $employee = Employee::factory()->for($company)->create(['status' => 'active', 'manager_id' => $manager->id]);
    $managerUser = User::factory()->create(['company_id' => $company->id, 'employee_id' => $manager->id]);
    $hrUser = User::factory()->create(['company_id' => $company->id]);
    $outsider = User::factory()->create(['company_id' => $company->id]);
    foreach ([$managerUser, $hrUser, $outsider] as $u) {
        grantPermissions($u, $company, ['financial_requests.view', 'financial_requests.review', 'financial_requests.approve', 'financial_requests.manage']);
    }

    if ($withDefinition) {
        $definition = createWorkflowDefinitionWithSteps($company, [
            ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
            ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
        ]);
        $definition->update(['operation_type' => 'financial_request']);
        $definition->conditionSets->first()->steps->last()->update(['approver_strategy_config' => ['user_id' => $hrUser->id]]);
    }

    $type = FinancialRequestType::factory()->create(['company_id' => $company->id, 'code' => 'loan']);
    $request = FinancialRequest::factory()->create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'financial_request_type_id' => $type->id,
        'amount' => 1200, 'installments_count' => 12, 'installment_amount' => 100,
    ]);

    return compact('company', 'employee', 'manager', 'managerUser', 'hrUser', 'outsider', 'request');
}

function finCall($test, User $as, array $w, string $action, array $body = [])
{
    Sanctum::actingAs($as, ['*']);

    return $test->postJson("/api/companies/{$w['company']->id}/financial-requests/{$w['request']->id}/{$action}", $body);
}

function finToPendingApproval($test, array $w): void
{
    finCall($test, $w['hrUser'], $w, 'submit')->assertStatus(200);
    finCall($test, $w['hrUser'], $w, 'review')->assertStatus(200);
    finCall($test, $w['hrUser'], $w, 'forward-for-approval')->assertStatus(200);
}

test('with an active definition, submitting starts a workflow instance linked to the request', function () {
    $w = finWorkflowWorld();
    finCall($this, $w['hrUser'], $w, 'submit')->assertStatus(200);

    $request = $w['request']->fresh();
    expect($request->workflow_instance_id)->not->toBeNull();
    $instance = WorkflowInstance::findOrFail($request->workflow_instance_id);
    expect($instance->operation_type)->toBe('financial_request')->and($instance->steps)->toHaveCount(2);
});

test('only the resolved approver of the current step can approve; steps run sequentially to final approval', function () {
    $w = finWorkflowWorld();
    finToPendingApproval($this, $w);

    // permission holder who is NOT the resolved approver is refused (outside the resolved step)
    finCall($this, $w['outsider'], $w, 'approve')->assertStatus(403)->assertJsonPath('error', 'not_the_assigned_approver');
    expect($w['request']->fresh()->status->value)->toBe('pending_approval');

    // step 1: direct manager -> request stays pending (no business effect yet)
    finCall($this, $w['managerUser'], $w, 'approve')->assertStatus(200);
    expect($w['request']->fresh()->status->value)->toBe('pending_approval');

    // the manager cannot approve again (duplicate approval) nor act on the HR step
    finCall($this, $w['managerUser'], $w, 'approve')->assertStatus(403);

    // step 2: HR final approval -> request approved
    finCall($this, $w['hrUser'], $w, 'approve')->assertStatus(200);
    expect($w['request']->fresh()->status->value)->toBe('approved');
    expect(WorkflowInstance::find($w['request']->fresh()->workflow_instance_id)->status->value)->toBe('approved');

    // approving once more is an invalid transition, not a silent success
    finCall($this, $w['hrUser'], $w, 'approve')->assertStatus(409);
});

test('rejection by the resolved approver rejects both the instance and the request with the reason', function () {
    $w = finWorkflowWorld();
    finToPendingApproval($this, $w);

    finCall($this, $w['outsider'], $w, 'reject', ['reason' => 'no'])->assertStatus(403);
    finCall($this, $w['managerUser'], $w, 'reject', ['reason' => 'Not justified'])->assertStatus(200);

    $request = $w['request']->fresh();
    expect($request->status->value)->toBe('rejected')->and($request->decision_reason)->toBe('Not justified');
    expect(WorkflowInstance::find($request->workflow_instance_id)->status->value)->toBe('rejected');
});

test('cancelling the request cancels its open workflow instance', function () {
    $w = finWorkflowWorld();
    finCall($this, $w['hrUser'], $w, 'submit')->assertStatus(200);
    finCall($this, $w['hrUser'], $w, 'cancel')->assertStatus(200);

    $request = $w['request']->fresh();
    expect($request->status->value)->toBe('cancelled');
    expect(WorkflowInstance::find($request->workflow_instance_id)->status->value)->toBe('cancelled');
});

test('editing the definition after submission does not alter the running instance', function () {
    $w = finWorkflowWorld();
    finCall($this, $w['hrUser'], $w, 'submit')->assertStatus(200);
    $instanceId = $w['request']->fresh()->workflow_instance_id;

    $set = WorkflowDefinition::where('company_id', $w['company']->id)->first()->conditionSets->first();
    $set->steps()->create(['step_order' => 3, 'name' => 'Extra', 'approver_strategy_type' => 'direct_manager', 'approver_strategy_config' => null, 'is_final_approval' => false]);

    expect(WorkflowInstance::find($instanceId)->steps()->count())->toBe(2);
});

test('a company without a definition keeps the existing permission-gated flow', function () {
    $w = finWorkflowWorld(withDefinition: false);
    finToPendingApproval($this, $w);

    finCall($this, $w['outsider'], $w, 'approve')->assertStatus(200);

    $request = $w['request']->fresh();
    expect($request->status->value)->toBe('approved')->and($request->workflow_instance_id)->toBeNull();
});

test('another company\'s definition never governs this company\'s request (tenant isolation)', function () {
    $w = finWorkflowWorld(withDefinition: false);
    $other = Company::factory()->create();
    $definition = createWorkflowDefinitionWithSteps($other, [['name' => 'X', 'approver_strategy_type' => 'direct_manager', 'is_final_approval' => true]]);
    $definition->update(['operation_type' => 'financial_request']);

    finCall($this, $w['hrUser'], $w, 'submit')->assertStatus(200);

    expect($w['request']->fresh()->workflow_instance_id)->toBeNull();
});

test('a request that has an instance cannot be decided outside the engine when the instance is missing but a definition exists', function () {
    $w = finWorkflowWorld(withDefinition: false);
    finToPendingApproval($this, $w);

    // company later defines a workflow; the pre-existing request has no instance -> fail closed
    $definition = createWorkflowDefinitionWithSteps($w['company'], [['name' => 'A', 'approver_strategy_type' => 'direct_manager', 'is_final_approval' => true]]);
    $definition->update(['operation_type' => 'financial_request']);

    finCall($this, $w['outsider'], $w, 'approve')->assertStatus(409)->assertJsonPath('error', 'workflow_required');
    expect($w['request']->fresh()->status->value)->toBe('pending_approval');
});
