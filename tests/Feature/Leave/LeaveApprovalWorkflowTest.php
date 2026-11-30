<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Workflow\Exceptions\UnauthorizedCancellationException;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function leaveWorld(bool $withDefinition = true, bool $withManager = true): array
{
    $company = Company::factory()->create();
    $manager = Employee::factory()->for($company)->create(['status' => 'active']);
    $employee = Employee::factory()->for($company)->create(['status' => 'active', 'manager_id' => $withManager ? $manager->id : null]);
    $managerUser = User::factory()->create(['company_id' => $company->id, 'employee_id' => $manager->id]);
    $employeeUser = User::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);
    $hrUser = User::factory()->create(['company_id' => $company->id]);
    $outsider = User::factory()->create(['company_id' => $company->id]);
    $leaveType = LeaveType::factory()->create(['company_id' => $company->id]);

    // Policy layer: deciding leave needs the explicit permission. The Workflow engine layer (resolved
    // approver of the current step) is what these tests verify, so the "outsider" holds the
    // permission too but is not an approver of any step.
    foreach ([$managerUser, $hrUser, $outsider] as $decider) {
        grantPermissions($decider, $company, ['leave.requests.approve', 'leave.requests.reject', 'leave.requests.return']);
    }

    $svc = app(LeaveBalanceService::class);
    $account = $svc->findOrCreateAccount($company->id, $employee->id, $leaveType->id, now()->year);
    $svc->grantEntitlement($account, 21);

    if ($withDefinition) {
        $definition = createWorkflowDefinitionWithSteps($company, [
            ['name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
            ['name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
        ]);
        $definition->update(['operation_type' => 'leave_request']);
        $definition->conditionSets->first()->steps->last()->update(['approver_strategy_config' => ['user_id' => $hrUser->id]]);
    }

    return compact('company', 'employee', 'manager', 'managerUser', 'employeeUser', 'hrUser', 'outsider', 'leaveType', 'account');
}

function submitLeave(array $w, ?int $submitterId = null): LeaveRequest
{
    return app(SubmitLeaveRequestAction::class)->execute(
        companyId: $w['company']->id, employeeId: $w['employee']->id, leaveTypeId: $w['leaveType']->id,
        startDate: Carbon::parse(now()->year.'-11-10'), endDate: Carbon::parse(now()->year.'-11-11'),
        halfDayStart: false, halfDayEnd: false, reason: 'Trip', attachmentPath: null,
        submittedByUserId: $submitterId ?? $w['employeeUser']->id,
    );
}

function leaveCall(User $user, array $w, LeaveRequest $r, string $action, array $body = [])
{
    test()->actingAs($user, 'sanctum');

    return test()->postJson("/api/companies/{$w['company']->id}/leave-requests/{$r->id}/{$action}", $body);
}

test('with a configured workflow the leave is approved only after every step by its resolved approver', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    expect($r->workflow_instance_id)->not->toBeNull();

    leaveCall($w['managerUser'], $w, $r, 'approve')->assertOk();
    expect($r->fresh()->status->value)->toBe('pending');
    expect((float) $w['account']->fresh()->used_days)->toBe(0.0);

    leaveCall($w['hrUser'], $w, $r, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    expect((float) $w['account']->fresh()->used_days)->toBe(2.0)->and((float) $w['account']->fresh()->reserved_days)->toBe(0.0);

    // replay after completion: refused, balance not consumed twice
    leaveCall($w['hrUser'], $w, $r, 'approve')->assertStatus(409);
    expect((float) $w['account']->fresh()->used_days)->toBe(2.0);
});

test('anyone who is not the resolved approver of the current step cannot approve or reject the leave', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    foreach (['hrUser', 'outsider', 'employeeUser'] as $key) {
        $response = leaveCall($w[$key], $w, $r, 'approve')->assertStatus(403);
        // The owner is stopped earlier by the policy's self-approval rule; everyone else by the engine.
        if ($key !== 'employeeUser') {
            $response->assertJsonPath('error', 'not_the_assigned_approver');
        }
        leaveCall($w[$key], $w, $r, 'reject', ['decision_reason' => 'no'])->assertStatus(403);
    }

    expect($r->fresh()->status->value)->toBe('pending')->and((float) $w['account']->fresh()->reserved_days)->toBe(2.0);
});

test('the approver cannot skip ahead: the manager cannot also approve the HR step', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    leaveCall($w['managerUser'], $w, $r, 'approve')->assertOk();
    leaveCall($w['managerUser'], $w, $r, 'approve')->assertStatus(403);
    expect($r->fresh()->status->value)->toBe('pending');
});

test('a rejection by the approver rejects the leave and releases the reserved balance', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    leaveCall($w['managerUser'], $w, $r, 'reject', ['decision_reason' => 'Coverage'])->assertOk()->assertJsonPath('data.status', 'rejected');

    expect((float) $w['account']->fresh()->reserved_days)->toBe(0.0)->and((float) $w['account']->fresh()->used_days)->toBe(0.0);
    leaveCall($w['managerUser'], $w, $r, 'approve')->assertStatus(409);
});

test('an unresolvable approver blocks the leave instead of letting it through', function () {
    $w = leaveWorld(withManager: false);
    $r = submitLeave($w);

    foreach (['managerUser', 'hrUser', 'outsider'] as $key) {
        leaveCall($w[$key], $w, $r, 'approve')->assertStatus(422)->assertJsonPath('error', 'approver_not_resolved');
    }
    expect($r->fresh()->status->value)->toBe('pending')->and((float) $w['account']->fresh()->used_days)->toBe(0.0);
});

test('cancelling the leave also cancels its workflow instance', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    leaveCall($w['employeeUser'], $w, $r, 'cancel', ['cancellation_reason' => 'Plans changed'])->assertOk();

    expect($r->fresh()->status->value)->toBe('cancelled')
        ->and(WorkflowInstance::find($r->workflow_instance_id)->status->value)->toBe('cancelled');
});

test('no active definition: submit fails closed, even with the env override empty (F-02)', function () {
    config(['workflow_enforcement.require_definition_for' => []]);
    $w = leaveWorld(withDefinition: false);

    try {
        submitLeave($w);
        $this->fail('Expected the submit to be refused.');
    } catch (LeaveValidationException $e) {
        expect($e->code)->toBe('workflow_not_configured');
    }

    expect(LeaveRequest::count())->toBe(0);
    expect((float) $w['account']->fresh()->reserved_days)->toBe(0.0);
});

test('an inactive definition does not count: submit fails closed (F-02)', function () {
    $w = leaveWorld();
    WorkflowDefinition::query()->where('company_id', $w['company']->id)->update(['status' => 'inactive']);

    expect(fn () => submitLeave($w))->toThrow(LeaveValidationException::class);
    expect(LeaveRequest::count())->toBe(0);
});

test('a request with no workflow instance can never be decided on a flat path, with or without a definition (F-02)', function () {
    foreach ([false, true] as $withDefinition) {
        $w = leaveWorld(withDefinition: $withDefinition);
        $r = LeaveRequest::factory()->create([
            'company_id' => $w['company']->id, 'employee_id' => $w['employee']->id,
            'leave_type_id' => $w['leaveType']->id, 'status' => 'pending', 'workflow_instance_id' => null,
        ]);

        leaveCall($w['outsider'], $w, $r, 'approve')->assertStatus(409)->assertJsonPath('error', 'workflow_required');
        leaveCall($w['outsider'], $w, $r, 'reject', ['decision_reason' => 'no'])->assertStatus(409)->assertJsonPath('error', 'workflow_required');
        expect($r->fresh()->status->value)->toBe('pending');
    }
});

test('a valid instance is decided by its resolved approver only (F-02)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    expect($r->workflow_instance_id)->not->toBeNull();
    leaveCall($w['outsider'], $w, $r, 'approve')->assertStatus(403);
    leaveCall($w['managerUser'], $w, $r, 'approve')->assertOk();
});

test('the resolved approver still needs the explicit leave permission (F-01/F-02)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    $w['managerUser']->roles()->detach();

    leaveCall($w['managerUser'], $w, $r, 'approve')->assertStatus(403);
    expect($r->fresh()->status->value)->toBe('pending');
    expect(WorkflowInstance::find($r->workflow_instance_id)->current_step_order)->toBe(1);
});

test('an employee can never approve their own leave even when holding the permission (F-01)', function () {
    $w = leaveWorld();
    grantPermissions($w['employeeUser'], $w['company'], ['leave.requests.approve', 'leave.requests.reject']);
    $r = submitLeave($w);

    leaveCall($w['employeeUser'], $w, $r, 'approve')->assertStatus(403);
    leaveCall($w['employeeUser'], $w, $r, 'reject', ['decision_reason' => 'x'])->assertStatus(403);
    expect($r->fresh()->status->value)->toBe('pending');
});

test('another company cannot decide a leave of this company', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    $otherCompany = Company::factory()->create();
    $spy = User::factory()->create(['company_id' => $otherCompany->id]);

    leaveCall($spy, $w, $r, 'approve')->assertStatus(403);
    expect($r->fresh()->status->value)->toBe('pending');
});

test('a former direct manager cannot approve after reassignment but the current manager can', function () {
    $w = leaveWorld();
    $request = submitLeave($w);
    $newManager = Employee::factory()->for($w['company'])->create(['status' => 'active']);
    $newManagerUser = User::factory()->create([
        'company_id' => $w['company']->id,
        'employee_id' => $newManager->id,
    ]);
    grantPermissions($newManagerUser, $w['company'], ['leave.requests.approve']);
    $w['employee']->update(['manager_id' => $newManager->id]);

    leaveCall($w['managerUser'], $w, $request, 'approve')->assertStatus(403);
    leaveCall($newManagerUser, $w, $request, 'approve')->assertOk();

    expect($request->fresh()->status->value)->toBe('pending')
        ->and(WorkflowInstance::find($request->workflow_instance_id)->steps()->first()->resolved_approver_user_id)
        ->toBe($newManagerUser->id);
});

/* ---------------------------------------------------------------- F-08: return / edit / resubmit */

function wfPost(User $user, array $w, int $instanceId, string $action, array $body = [])
{
    test()->actingAs($user, 'sanctum');

    return test()->postJson("/api/companies/{$w['company']->id}/workflow-instances/{$instanceId}/{$action}", $body);
}

test('generic workflow rejection requires leave permission and keeps request status synchronized', function () {
    $w = leaveWorld();
    $request = submitLeave($w);
    $manager = $w['managerUser'];
    $manager->roles()->detach();
    grantPermission($manager, 'workflow.instances.act', $w['company']->id);

    wfPost($manager, $w, (int) $request->workflow_instance_id, 'reject', [
        'expected_step_order' => 1,
        'reason' => 'Insufficient coverage',
    ])->assertForbidden();

    expect($request->fresh()->status->value)->toBe('pending')
        ->and(WorkflowInstance::find($request->workflow_instance_id)->status->value)->toBe('pending_approval')
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(2.0);

    grantPermission($manager, 'leave.requests.reject', $w['company']->id);
    wfPost($manager, $w, (int) $request->workflow_instance_id, 'reject', [
        'expected_step_order' => 1,
        'reason' => 'Insufficient coverage',
    ])->assertOk()->assertJsonPath('data.status', 'rejected');

    expect($request->fresh()->status->value)->toBe('rejected')
        ->and(WorkflowInstance::find($request->workflow_instance_id)->status->value)->toBe('rejected')
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(0.0);
});

test('generic workflow approval also requires leave permission and synchronizes the request', function () {
    $w = leaveWorld();
    $request = submitLeave($w);
    $manager = $w['managerUser'];
    $manager->roles()->detach();
    grantPermission($manager, 'workflow.instances.act', $w['company']->id);

    wfPost($manager, $w, (int) $request->workflow_instance_id, 'approve', [
        'expected_step_order' => 1,
    ])->assertForbidden();

    expect($request->fresh()->status->value)->toBe('pending')
        ->and(WorkflowInstance::find($request->workflow_instance_id)->current_step_order)->toBe(1);

    grantPermission($manager, 'leave.requests.approve', $w['company']->id);
    wfPost($manager, $w, (int) $request->workflow_instance_id, 'approve', [
        'expected_step_order' => 1,
    ])->assertOk()->assertJsonPath('data.current_step_order', 2);

    grantPermission($w['hrUser'], 'workflow.instances.act', $w['company']->id);
    wfPost($w['hrUser'], $w, (int) $request->workflow_instance_id, 'approve', [
        'expected_step_order' => 2,
    ])->assertOk()->assertJsonPath('data.status', 'approved');

    expect($request->fresh()->status->value)->toBe('approved')
        ->and((float) $w['account']->fresh()->used_days)->toBe(2.0)
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(0.0);
});

test('the resolved approver returns a leave: request, instance, step and history move together and the reservation is kept (F-08)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    leaveCall($w['managerUser'], $w, $r, 'return', ['reason' => 'Please fix the dates'])->assertOk()->assertJsonPath('data.status', 'returned');

    $instance = WorkflowInstance::with(['steps', 'actions'])->find($r->workflow_instance_id);
    expect($instance->status->value)->toBe('returned')
        ->and($instance->steps->firstWhere('step_order', 1)->status->value)->toBe('returned')
        ->and($instance->actions->last()->action->value)->toBe('return')
        ->and($instance->actions->last()->reason)->toBe('Please fix the dates')
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(2.0)
        ->and($r->fresh()->decision_reason)->toBe('Please fix the dates');
});

test('only the resolved approver holding leave.requests.return can return a leave (F-08)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    leaveCall($w['outsider'], $w, $r, 'return', ['reason' => 'x'])->assertStatus(403);
    leaveCall($w['employeeUser'], $w, $r, 'return', ['reason' => 'x'])->assertStatus(403);
    $w['managerUser']->roles()->detach();
    leaveCall($w['managerUser'], $w, $r, 'return', ['reason' => 'x'])->assertStatus(403);

    expect($r->fresh()->status->value)->toBe('pending');
});

test('the requester edits and resubmits: the chain restarts at step 1 and earlier decisions stay in the history (F-08)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    leaveCall($w['managerUser'], $w, $r, 'approve')->assertOk(); // step 1 approved, now at HR
    leaveCall($w['hrUser'], $w, $r, 'return', ['reason' => 'Add detail'])->assertOk();

    leaveCall($w['employeeUser'], $w, $r, 'resubmit', ['reason' => 'Family trip, details attached'])
        ->assertOk()->assertJsonPath('data.status', 'pending');

    $instance = WorkflowInstance::with(['steps', 'actions'])->find($r->workflow_instance_id);
    expect($instance->status->value)->toBe('pending_approval')
        ->and($instance->current_step_order)->toBe(1)
        ->and($instance->steps->where('status.value', 'current')->count())->toBe(1)
        ->and($instance->steps->firstWhere('step_order', 1)->resolved_approver_user_id)->toBe($w['managerUser']->id)
        ->and($instance->actions->pluck('action.value')->all())->toBe(['submit', 'approve', 'return', 'submit'])
        ->and($r->fresh()->reason)->toBe('Family trip, details attached')
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(2.0);

    // the full chain is required again
    leaveCall($w['hrUser'], $w, $r, 'approve')->assertStatus(403);
    leaveCall($w['managerUser'], $w, $r, 'approve')->assertOk();
    leaveCall($w['hrUser'], $w, $r, 'approve')->assertOk();
    expect($r->fresh()->status->value)->toBe('approved');
});

test('an unrelated user cannot resubmit someone else\'s returned leave (F-08)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    leaveCall($w['managerUser'], $w, $r, 'return', ['reason' => 'x'])->assertOk();

    leaveCall($w['outsider'], $w, $r, 'resubmit', ['reason' => 'hijack'])->assertStatus(403);

    expect($r->fresh()->status->value)->toBe('returned')->and($r->fresh()->reason)->toBe('Trip');
});

test('resubmit is refused unless the leave is returned, and cannot change the day count (F-08)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    leaveCall($w['employeeUser'], $w, $r, 'resubmit', ['reason' => 'x'])->assertStatus(409); // still pending

    leaveCall($w['managerUser'], $w, $r, 'return', ['reason' => 'x'])->assertOk();
    leaveCall($w['employeeUser'], $w, $r, 'resubmit', ['end_date' => now()->year.'-11-14'])
        ->assertStatus(422)->assertJsonPath('error', 'resubmit_changes_balance');
    leaveCall($w['employeeUser'], $w, $r, 'resubmit', ['employee_id' => 999])->assertStatus(422);

    expect($r->fresh()->status->value)->toBe('returned')
        ->and(WorkflowInstance::find($r->workflow_instance_id)->status->value)->toBe('returned');
});

test('a returned leave can still be cancelled by its owner and releases the reservation (F-08)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    leaveCall($w['managerUser'], $w, $r, 'return', ['reason' => 'x'])->assertOk();

    leaveCall($w['employeeUser'], $w, $r, 'cancel', ['cancellation_reason' => 'changed plans'])->assertOk();

    expect($r->fresh()->status->value)->toBe('cancelled')
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(0.0)
        ->and(WorkflowInstance::find($r->workflow_instance_id)->status->value)->toBe('cancelled');
});

/* ---------------------------------------------------------------- F-03: cancellation authority */

test('the requester cancels via the workflow endpoint: instance, steps, leave and balance end consistent (F-03)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);

    wfPost($w['employeeUser'], $w, $r->workflow_instance_id, 'cancel', ['reason' => 'No longer needed'])->assertOk();

    $instance = WorkflowInstance::with(['steps', 'actions'])->find($r->workflow_instance_id);
    expect($instance->status->value)->toBe('cancelled')
        ->and($instance->current_step_order)->toBeNull()
        ->and($instance->steps->where('status.value', 'current')->count())->toBe(0)
        ->and($instance->steps->where('status.value', 'pending')->count())->toBe(0)
        ->and($instance->actions->last()->action->value)->toBe('cancel')
        ->and($instance->actions->last()->actor_user_id)->toBe($w['employeeUser']->id)
        ->and($instance->actions->last()->reason)->toBe('No longer needed')
        ->and($r->fresh()->status->value)->toBe('cancelled')
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(0.0)
        ->and(AuditLog::where('operation', 'workflow.instance.cancelled')->where('entity_id', $instance->id)->exists())->toBeTrue();
});

test('workflow.instances.act alone does not allow cancelling: neither approver nor unrelated actor (F-03)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    foreach ([$w['managerUser'], $w['outsider']] as $actor) {
        grantPermissions($actor, $w['company'], ['workflow.instances.act']);
    }

    wfPost($w['managerUser'], $w, $r->workflow_instance_id, 'cancel', ['reason' => 'x'])->assertStatus(403);
    wfPost($w['outsider'], $w, $r->workflow_instance_id, 'cancel', ['reason' => 'x'])->assertStatus(403);

    expect(WorkflowInstance::find($r->workflow_instance_id)->status->value)->toBe('pending_approval')
        ->and($r->fresh()->status->value)->toBe('pending');
});

test('an administrator with workflow.instances.cancel can cancel any request of the company (F-03)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    grantPermissions($w['outsider'], $w['company'], ['workflow.instances.cancel']);

    wfPost($w['outsider'], $w, $r->workflow_instance_id, 'cancel', ['reason' => 'Admin cleanup'])->assertOk();

    expect($r->fresh()->status->value)->toBe('cancelled');
});

test('the service layer refuses an unauthorized actor even when called directly (F-03)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    $instance = WorkflowInstance::find($r->workflow_instance_id);
    $service = app(WorkflowTransitionService::class);

    expect(fn () => $service->cancel($instance, $w['outsider'], 'x'))
        ->toThrow(UnauthorizedCancellationException::class);
    expect(fn () => $service->cancel($instance, $w['managerUser'], 'x'))
        ->toThrow(UnauthorizedCancellationException::class);

    $foreign = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    grantPermissions($foreign, $foreign->company, ['workflow.instances.cancel']);
    expect(fn () => $service->cancel($instance, $foreign, 'x'))
        ->toThrow(UnauthorizedCancellationException::class);

    expect($instance->fresh()->status->value)->toBe('pending_approval');
});

test('the requester cannot cancel an already approved instance through the engine; an administrator can (F-03)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    leaveCall($w['managerUser'], $w, $r, 'approve')->assertOk();
    leaveCall($w['hrUser'], $w, $r, 'approve')->assertOk();
    $instance = WorkflowInstance::find($r->workflow_instance_id);
    $service = app(WorkflowTransitionService::class);

    expect($instance->status->value)->toBe('approved');
    expect(fn () => $service->cancel($instance, $w['employeeUser'], 'oops'))
        ->toThrow(UnauthorizedCancellationException::class);

    grantPermissions($w['hrUser'], $w['company'], ['workflow.instances.cancel']);
    $service->cancel($instance, $w['hrUser'], 'admin');
    expect($instance->fresh()->status->value)->toBe('cancelled');
});

test('a terminal instance cannot be cancelled again (F-03)', function () {
    $w = leaveWorld();
    $r = submitLeave($w);
    leaveCall($w['employeeUser'], $w, $r, 'cancel', ['cancellation_reason' => 'x'])->assertOk();

    wfPost($w['employeeUser'], $w, $r->workflow_instance_id, 'cancel', ['reason' => 'again'])->assertStatus(422);
});
