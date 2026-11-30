<?php

use App\Application\Actions\Workflow\StartWorkflowInstanceAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Job;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Real (HierarchyApproverResolver) resolution against live organizational data. These tests do NOT
 * call useResolvedApprover(): the production binding is in effect.
 */
function wfWorld(array $steps): array
{
    $company = Company::factory()->create();
    $manager = Employee::factory()->for($company)->create(['status' => 'active']);
    $employee = Employee::factory()->for($company)->create(['manager_id' => $manager->id, 'status' => 'active']);
    $managerUser = User::factory()->create(['company_id' => $company->id, 'employee_id' => $manager->id]);
    $employeeUser = User::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);
    $hrUser = User::factory()->create(['company_id' => $company->id]);
    $outsider = User::factory()->create(['company_id' => $company->id]);

    foreach ([$managerUser, $employeeUser, $hrUser, $outsider] as $u) {
        grantPermission($u, 'workflow.instances.act', $company->id);
        grantPermission($u, 'workflow.instances.view', $company->id);
    }

    $definition = createWorkflowDefinitionWithSteps($company, $steps);
    foreach ($definition->conditionSets->first()->steps as $step) {
        if ($step->approver_strategy_type === 'hr') {
            $step->update(['approver_strategy_config' => ['user_id' => $hrUser->id]]);
        }
    }
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition->fresh('conditionSets.steps'), $employee, $employeeUser);

    return compact('company', 'manager', 'employee', 'managerUser', 'employeeUser', 'hrUser', 'outsider', 'instance', 'definition');
}

function wfAct(User $user, Company $company, WorkflowInstance $instance, string $action, array $body = [])
{
    test()->actingAs($user, 'sanctum');

    return test()->postJson("/api/companies/{$company->id}/workflow-instances/{$instance->id}/{$action}", $body);
}

$twoSteps = [
    ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
    ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
];

test('direct manager then designated HR resolve from live data and the chain completes in order', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));

    expect($instance->steps[0]->resolved_approver_user_id)->toBe($managerUser->id)
        ->and($instance->steps[0]->resolution_status->value)->toBe('resolved');

    wfAct($managerUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertOk()->assertJsonPath('data.current_step_order', 2);

    // The manager cannot also decide step 2, and HR is now the resolved approver.
    wfAct($managerUser, $company, $instance, 'approve', ['expected_step_order' => 2])->assertStatus(403);
    expect($instance->fresh('steps')->steps[1]->resolved_approver_user_id)->toBe($hrUser->id);

    wfAct($hrUser, $company, $instance, 'approve', ['expected_step_order' => 2])->assertOk()->assertJsonPath('data.status', 'approved');
});

test('holding workflow.instances.act is not enough: only the resolved approver can decide', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));

    foreach ([$outsider, $hrUser] as $notTheApprover) {
        wfAct($notTheApprover, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(403);
        wfAct($notTheApprover, $company, $instance, 'reject', ['expected_step_order' => 1, 'reason' => 'x'])->assertStatus(403);
        wfAct($notTheApprover, $company, $instance, 'return', ['expected_step_order' => 1, 'reason' => 'x'])->assertStatus(403);
    }

    $fresh = $instance->fresh('steps');
    expect($fresh->status->value)->toBe('pending_approval')->and($fresh->steps[0]->status->value)->toBe('current')->and($fresh->actions)->toHaveCount(1);
});

test('the employee can never approve, reject or return their own request', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));

    wfAct($employeeUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(403);
    wfAct($employeeUser, $company, $instance, 'reject', ['expected_step_order' => 1, 'reason' => 'x'])->assertStatus(403);
    expect($instance->fresh()->status->value)->toBe('pending_approval');
});

test('if the resolved approver is the request owner resolution fails closed instead of self-approving', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $employeeUser = User::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);
    $definition = createWorkflowDefinitionWithSteps($company, [['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true]]);
    $definition->conditionSets->first()->steps->first()->update(['approver_strategy_config' => ['user_id' => $employeeUser->id]]);

    $instance = app(StartWorkflowInstanceAction::class)->execute($definition->fresh('conditionSets.steps'), $employee, $employeeUser);

    expect($instance->steps[0]->resolution_status->value)->toBe('resolution_failed')->and($instance->steps[0]->resolved_approver_user_id)->toBeNull();
    grantPermission($employeeUser, 'workflow.instances.act', $company->id);
    wfAct($employeeUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(422);
});

test('a missing manager leaves the step unresolved, blocks everyone, and recovers after the data is fixed', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));
    $employee->update(['manager_id' => null]);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition->fresh('conditionSets.steps'), $employee->fresh(), $employeeUser);

    expect($instance->steps[0]->resolution_status->value)->toBe('resolution_failed');

    foreach ([$managerUser, $hrUser, $outsider] as $anyone) {
        wfAct($anyone, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(422);
    }
    expect($instance->fresh()->status->value)->toBe('pending_approval')->and($instance->fresh('steps')->steps[0]->status->value)->toBe('current');

    // Re-resolving without fixing anything changes nothing.
    wfAct($outsider, $company, $instance, 'resolve-approver')->assertOk();
    expect($instance->fresh('steps')->steps[0]->resolution_status->value)->toBe('resolution_failed');

    $employee->update(['manager_id' => $manager->id]);
    wfAct($outsider, $company, $instance, 'resolve-approver')->assertOk();
    wfAct($outsider, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(403);
    wfAct($managerUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertOk();
});

test('a non-employee subject cannot satisfy an employee-based strategy, so nothing is approvable', function () use ($twoSteps) {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    grantPermission($user, 'workflow.instances.act', $company->id);
    $definition = createWorkflowDefinitionWithSteps($company, $twoSteps);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $company, $user);

    expect($instance->steps[0]->resolution_status->value)->toBe('unresolved');
    wfAct($user, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(422);
});

test('rejecting by the approver ends the chain, records who and why, and cannot be repeated', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));

    wfAct($managerUser, $company, $instance, 'reject', ['expected_step_order' => 1])->assertStatus(422); // reason required
    wfAct($managerUser, $company, $instance, 'reject', ['expected_step_order' => 1, 'reason' => 'Not justified'])->assertOk()->assertJsonPath('data.status', 'rejected');

    $fresh = $instance->fresh(['steps', 'actions']);
    $action = $fresh->actions->firstWhere('action.value', 'reject');
    expect($action->actor_user_id)->toBe($managerUser->id)->and($action->reason)->toBe('Not justified')->and($fresh->steps[1]->status->value)->toBe('pending');

    wfAct($managerUser, $company, $instance, 'reject', ['expected_step_order' => 1, 'reason' => 'again'])->assertStatus(422);
    wfAct($hrUser, $company, $instance, 'approve', ['expected_step_order' => 2])->assertStatus(422);
});

test('a decision cannot be repeated or replayed and cannot skip a step', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));

    // Step 2 cannot be approved while step 1 is current (no skipping).
    wfAct($hrUser, $company, $instance, 'approve', ['expected_step_order' => 2])->assertStatus(422);

    wfAct($managerUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertOk();
    wfAct($managerUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(422); // replay

    $approvals = $instance->fresh('actions')->actions->where('action.value', 'approve');
    expect($approvals)->toHaveCount(1);
});

test('a former manager cannot act after the employee is assigned to a new manager', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));
    $newManager = Employee::factory()->for($company)->create(['status' => 'active']);
    $newManagerUser = User::factory()->create(['company_id' => $company->id, 'employee_id' => $newManager->id]);
    grantPermission($newManagerUser, 'workflow.instances.act', $company->id);
    $employee->update(['manager_id' => $newManager->id]);

    wfAct($outsider, $company, $instance, 'resolve-approver')->assertOk();

    expect($instance->fresh('steps')->steps[0]->resolved_approver_user_id)->toBe($managerUser->id);
    wfAct($managerUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(403);
    wfAct($newManagerUser, $company, $instance, 'approve', ['expected_step_order' => 1])->assertOk();
    expect($instance->fresh('steps')->steps[0]->resolved_approver_user_id)->toBe($newManagerUser->id);
});

test('strategies that cannot produce exactly one valid approver fail closed', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $creator = User::factory()->create(['company_id' => $company->id]);
    $job = Job::factory()->create(['company_id' => $company->id, 'unit_id' => null]);

    $run = function (string $strategy, array $config) use ($company, $employee, $creator) {
        // Free the (company, operation, version) slot used by the previous definition in this test.
        foreach (WorkflowDefinition::query()->where('company_id', $company->id)->where('operation_type', 'test_operation')->get() as $previous) {
            $previous->update(['operation_type' => 'retired_'.$previous->id]);
        }
        $definition = createWorkflowDefinitionWithSteps($company, [['name' => 'S', 'approver_strategy_type' => $strategy, 'is_final_approval' => true]]);
        $definition->conditionSets->first()->steps->first()->update(['approver_strategy_config' => $config]);

        return app(StartWorkflowInstanceAction::class)->execute($definition->fresh('conditionSets.steps'), $employee, $creator)->steps[0];
    };

    // job_title: nobody holds it -> failed; two holders -> failed (never "pick the first")
    expect($run('job_title', ['job_id' => $job->id])->resolution_status->value)->toBe('resolution_failed');
    foreach ([1, 2] as $i) {
        $holder = Employee::factory()->for($company)->create(['job_id' => $job->id, 'status' => 'active']);
        User::factory()->create(['company_id' => $company->id, 'employee_id' => $holder->id]);
    }
    expect($run('job_title', ['job_id' => $job->id])->resolution_status->value)->toBe('resolution_failed');
    Employee::where('job_id', $job->id)->orderBy('id')->first()->update(['status' => 'terminated']);
    $step = $run('job_title', ['job_id' => $job->id]);
    expect($step->resolution_status->value)->toBe('resolved');

    // designated user: other company, inactive, missing config, unknown strategy
    $foreign = User::factory()->create(['company_id' => $other->id]);
    expect($run('hr', ['user_id' => $foreign->id])->resolution_status->value)->toBe('resolution_failed');
    $inactive = User::factory()->create(['company_id' => $company->id, 'status' => 'inactive']);
    expect($run('hr', ['user_id' => $inactive->id])->resolution_status->value)->toBe('resolution_failed');
    expect($run('hr', [])->resolution_status->value)->toBe('resolution_failed');
    expect($run('astrologer', [])->resolution_status->value)->toBe('unresolved');
});

test('another company cannot decide or re-resolve an instance', function () use ($twoSteps) {
    extract(wfWorld($twoSteps));
    $otherCompany = Company::factory()->create();
    $spy = User::factory()->create(['company_id' => $otherCompany->id]);
    grantPermission($spy, 'workflow.instances.act', $otherCompany->id);

    wfAct($spy, $company, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(403);
    wfAct($spy, $company, $instance, 'resolve-approver')->assertStatus(403);
    wfAct($spy, $otherCompany, $instance, 'approve', ['expected_step_order' => 1])->assertStatus(404);
});
