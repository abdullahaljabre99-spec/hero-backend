<?php

use App\Application\Actions\Workflow\StartWorkflowInstanceAction;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Enums\StepStatus;
use App\Domain\Workflow\Enums\WorkflowState;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('workflow reads require view permission independently of act permission', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);
    $workflowUrl = "/api/companies/{$company->id}/workflow-instances";

    $this->actingAs($user, 'sanctum');
    $this->getJson($workflowUrl)->assertForbidden();
    $this->getJson("{$workflowUrl}/{$instance->id}")->assertForbidden();

    grantPermission($user, 'workflow.instances.view', $company->id);
    $this->getJson($workflowUrl)->assertOk();
    $this->getJson("{$workflowUrl}/{$instance->id}")->assertOk();
});

/**
 * Company itself is used as the workflow's polymorphic "subject" in these
 * tests — a legitimate, already-existing model, not a fabricated
 * business/test-only model standing in for a future Leave/Payroll record.
 * The engine does not care what the subject actually is (prompt §17).
 */
test('starting an instance snapshots the definition steps at that moment', function () {
    $company = Company::factory()->create();
    $creator = actingUser();
    $creator->update(['company_id' => $company->id]);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);

    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $creator);

    expect($instance->status)->toBe(WorkflowState::PendingApproval);
    expect($instance->current_step_order)->toBe(1);
    expect($instance->steps)->toHaveCount(2);
    expect($instance->steps->first()->status)->toBe(StepStatus::Current);
    expect($instance->steps->last()->status)->toBe(StepStatus::Pending);
    // No real ApproverResolver is bound yet (Phase 5+ concern) — every
    // step must honestly be unresolved, never a fabricated approver.
    expect($instance->steps->first()->resolution_status->value)->toBe('unresolved');
    expect($instance->steps->first()->resolved_approver_user_id)->toBeNull();

    $submitAction = $instance->actions->first();
    expect($submitAction->action->value)->toBe('submit');
});

test('changing the definition after an instance starts does not alter the existing instance', function () {
    $company = Company::factory()->create();
    $creator = actingUser();
    $creator->update(['company_id' => $company->id]);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager', 'is_final_approval' => true],
    ]);

    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $creator);
    $originalStepName = $instance->steps->first()->name;

    // Mutate the LIVE definition's step afterward.
    $definition->conditionSets->first()->steps->first()->update(['name' => 'Renamed Step']);

    $instance->refresh();
    expect($instance->steps->first()->name)->toBe($originalStepName);
    expect($instance->steps->first()->name)->not->toBe('Renamed Step');
});

test('a single-step final-approval workflow resolves directly to approved', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    useResolvedApprover($user);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    $response = $this->postJson(
        "/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve",
        ['expected_step_order' => 1],
    );

    $response->assertStatus(200);
    $response->assertJsonPath('data.status', 'approved');
    $response->assertJsonPath('data.current_step_order', null);
});

test('a multi-step workflow advances to the next step on approve, then completes', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    useResolvedApprover($user);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    $step1 = $this->postJson(
        "/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve",
        ['expected_step_order' => 1],
    );
    $step1->assertStatus(200);
    $step1->assertJsonPath('data.status', 'pending_approval');
    $step1->assertJsonPath('data.current_step_order', 2);

    $step2 = $this->postJson(
        "/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve",
        ['expected_step_order' => 2],
    );
    $step2->assertStatus(200);
    $step2->assertJsonPath('data.status', 'approved');
});

test('rejecting requires a reason and records it', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    useResolvedApprover($user);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/reject", ['expected_step_order' => 1])
        ->assertStatus(422);

    $response = $this->postJson(
        "/api/companies/{$company->id}/workflow-instances/{$instance->id}/reject",
        ['expected_step_order' => 1, 'reason' => 'Insufficient balance'],
    );

    $response->assertStatus(200);
    $response->assertJsonPath('data.status', 'rejected');
});

test('a stale expected_step_order is rejected (concurrency guard)', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    useResolvedApprover($user);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    // First caller approves step 1, advancing the instance to step 2.
    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve", ['expected_step_order' => 1])
        ->assertStatus(200);

    // A second, stale request still expecting step 1 must be rejected —
    // simulates a concurrent/duplicate approval attempt.
    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve", ['expected_step_order' => 1])
        ->assertStatus(422);
});

test('acting on an already-terminal instance is rejected', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    app(WorkflowTransitionService::class)->cancel($instance, $user, 'No longer needed');

    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve", ['expected_step_order' => 1])
        ->assertStatus(422);
});

test('a user without workflow.instances.act cannot approve', function () {
    $company = Company::factory()->create();
    $creator = actingUser();
    $creator->update(['company_id' => $company->id]);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $creator);

    // No workflow.instances.act permission granted.
    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve", ['expected_step_order' => 1])
        ->assertStatus(403);
});

test('company A cannot view or act on company B workflow instances', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $userA = actingUser();
    $userA->update(['company_id' => $companyA->id]);
    grantPermission($userA, 'workflow.instances.act', $companyA->id);

    $userB = User::factory()->create(['company_id' => $companyB->id]);
    $definitionB = createWorkflowDefinitionWithSteps($companyB, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $instanceB = app(StartWorkflowInstanceAction::class)->execute($definitionB, $companyB, $userB);

    // Route-level tenant isolation: 404 before policy runs.
    $this->getJson("/api/companies/{$companyA->id}/workflow-instances/{$instanceB->id}")->assertStatus(404);

    // Direct attempt via the correct (company B) route: pure authorization failure.
    $this->postJson("/api/companies/{$companyB->id}/workflow-instances/{$instanceB->id}/approve", ['expected_step_order' => 1])
        ->assertStatus(403);
});

test('cancel requires a reason and is allowed from a non-terminal state', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/cancel", [])
        ->assertStatus(422);

    $response = $this->postJson(
        "/api/companies/{$company->id}/workflow-instances/{$instance->id}/cancel",
        ['reason' => 'Employee withdrew request'],
    );

    $response->assertStatus(200);
    $response->assertJsonPath('data.status', 'cancelled');
});

test('workflow history is append-only and preserves the full action trail', function () {
    $company = Company::factory()->create();
    $user = actingUser();
    $user->update(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
        ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    useResolvedApprover($user);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve", ['expected_step_order' => 1]);
    $this->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/approve", ['expected_step_order' => 2]);

    $instance->refresh();
    expect($instance->actions)->toHaveCount(3); // submit, approve x2
    expect($instance->actions->pluck('action.value')->all())->toBe(['submit', 'approve', 'approve']);
});
