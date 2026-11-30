<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Application\Actions\Workflow\StartWorkflowInstanceAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Workflow\Exceptions\InvalidWorkflowDefinitionException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\NoMatchingConditionSetException;
use App\Domain\Workflow\Models\WorkflowConditionSet;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** F-06 (definition structure / final approval) and F-09 (default condition set). */
function f06Manager(): array
{
    $company = Company::factory()->create();
    $user = actingUser();
    joinCompany($user, $company);
    grantPermission($user, 'workflow.definitions.manage', $company->id);

    return [$company, $user];
}

function f06Url(Company $company): string
{
    return "/api/companies/{$company->id}/workflow-definitions";
}

function f06Step(int $order, bool $final = false): array
{
    return ['step_order' => $order, 'name' => "Step {$order}", 'approver_strategy_type' => 'hr', 'is_final_approval' => $final];
}

function f06Payload(array $steps, array $overrides = []): array
{
    return array_replace([
        'name' => 'Leave approvals', 'operation_type' => 'leave_request', 'status' => 'active',
        'condition_sets' => [['name' => 'Default', 'is_default' => true, 'steps' => $steps]],
    ], $overrides);
}

it('accepts consecutive steps with the final flag on the last step', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([f06Step(1), f06Step(2), f06Step(3, true)]))->assertStatus(201);
});

it('accepts consecutive steps with no explicit final flag (the last step ends the chain)', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([f06Step(1), f06Step(2)]))->assertStatus(201);
});

it('rejects an early final-approval flag that would skip later approval steps', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([f06Step(1, true), f06Step(2)]))
        ->assertStatus(422)->assertJsonValidationErrors(['condition_sets.0.steps']);
});

it('rejects gaps in step ordering', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([f06Step(1), f06Step(3)]))->assertStatus(422);
});

it('rejects an ordering that does not start at 1', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([f06Step(2), f06Step(3)]))->assertStatus(422);
});

it('rejects duplicate step orders', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([f06Step(1), f06Step(1)]))->assertStatus(422);
});

it('rejects a condition set without steps', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([]))->assertStatus(422);
});

/* ---- F-09 default condition set ---- */

it('requires exactly one default condition set for an active definition (zero defaults)', function () {
    [$company] = f06Manager();
    $payload = f06Payload([f06Step(1, true)]);
    $payload['condition_sets'][0]['is_default'] = false;

    $this->postJson(f06Url($company), $payload)->assertStatus(422)->assertJsonValidationErrors(['condition_sets']);
});

it('accepts exactly one default condition set (one default)', function () {
    [$company] = f06Manager();

    $this->postJson(f06Url($company), f06Payload([f06Step(1, true)]))->assertStatus(201);
});

it('rejects more than one default condition set (multiple defaults)', function () {
    [$company] = f06Manager();
    $payload = f06Payload([f06Step(1, true)]);
    $payload['condition_sets'][] = ['name' => 'Second', 'is_default' => true, 'steps' => [f06Step(1, true)]];

    $this->postJson(f06Url($company), $payload)->assertStatus(422);
});

it('allows an inactive draft definition without a default but blocks its activation', function () {
    [$company] = f06Manager();
    $payload = f06Payload([f06Step(1, true)], ['status' => 'inactive']);
    $payload['condition_sets'][0]['is_default'] = false;

    $id = $this->postJson(f06Url($company), $payload)->assertStatus(201)->json('data.id');

    $this->patchJson(f06Url($company)."/{$id}", ['status' => 'active'])->assertStatus(422);
    expect(WorkflowDefinition::find($id)->status)->toBe('inactive');
});

it('blocks activating a stored definition whose structure is inconsistent', function () {
    [$company] = f06Manager();
    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'A', 'is_final_approval' => true], ['name' => 'B'],
    ]);
    $definition->update(['status' => 'inactive']);

    $this->patchJson(f06Url($company)."/{$definition->id}", ['status' => 'active'])->assertStatus(422);
});

/* ---- runtime ---- */

it('refuses to start an instance from a condition set with an early final flag', function () {
    $company = Company::factory()->create();
    $definition = createWorkflowDefinitionWithSteps($company, [['name' => 'A', 'is_final_approval' => true], ['name' => 'B']]);
    $employee = Employee::factory()->for($company)->create();
    $actor = User::factory()->create(['company_id' => $company->id]);

    expect(fn () => app(StartWorkflowInstanceAction::class)->execute($definition, $employee, $actor))
        ->toThrow(InvalidWorkflowDefinitionException::class);
});

it('runtime guard: an early final flag cannot terminate the engine while later steps remain', function () {
    $company = Company::factory()->create();
    $approver = User::factory()->create(['company_id' => $company->id]);
    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'A', 'approver_strategy_type' => 'hr'], ['name' => 'B', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $definition->conditionSets->first()->steps->each(fn ($s) => $s->update(['approver_strategy_config' => ['user_id' => $approver->id]]));
    $employee = Employee::factory()->for($company)->create();
    $actor = User::factory()->create(['company_id' => $company->id]);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $employee, $actor);

    // Corrupt the stored definition AFTER the instance exists (data drift): step 1 flagged final.
    $instance->steps()->where('step_order', 1)->update(['is_final_approval' => true]);

    expect(fn () => app(WorkflowTransitionService::class)->approve($instance->fresh(), $approver, 1))
        ->toThrow(InvalidWorkflowTransitionException::class);

    $fresh = WorkflowInstance::find($instance->id);
    expect($fresh->status->value)->not->toBe('approved')->and($fresh->current_step_order)->toBe(1);
});

it('a valid two-step chain only finishes at the last step', function () {
    $company = Company::factory()->create();
    $approver = User::factory()->create(['company_id' => $company->id]);
    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'A', 'approver_strategy_type' => 'hr'], ['name' => 'B', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
    ]);
    $definition->conditionSets->first()->steps->each(fn ($s) => $s->update(['approver_strategy_config' => ['user_id' => $approver->id]]));
    $employee = Employee::factory()->for($company)->create();
    $actor = User::factory()->create(['company_id' => $company->id]);
    $instance = app(StartWorkflowInstanceAction::class)->execute($definition, $employee, $actor);
    $svc = app(WorkflowTransitionService::class);

    expect($svc->approve($instance, $approver, 1)->status->value)->toBe('pending_approval');
    expect($svc->approve($instance->fresh(), $approver, 2)->status->value)->toBe('approved');
});

it('reports "no matching condition set" as a domain error from the leave submit, never an unhandled exception (F-09)', function () {
    $company = Company::factory()->create();
    defineLeaveWorkflow($company);
    // remove the default so nothing can match
    WorkflowConditionSet::query()->whereHas('definition', fn ($q) => $q->where('company_id', $company->id))->update(['is_default' => false]);
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $type = LeaveType::factory()->create(['company_id' => $company->id]);
    $svc = app(LeaveBalanceService::class);
    $svc->grantEntitlement($svc->findOrCreateAccount($company->id, $employee->id, $type->id, now()->year), 5);
    $user = User::factory()->create(['company_id' => $company->id]);

    try {
        app(SubmitLeaveRequestAction::class)->execute(
            companyId: $company->id, employeeId: $employee->id, leaveTypeId: $type->id,
            startDate: Carbon::parse(now()->year.'-11-10'), endDate: Carbon::parse(now()->year.'-11-10'),
            halfDayStart: false, halfDayEnd: false, reason: null, attachmentPath: null, submittedByUserId: $user->id,
        );
        $this->fail('Expected a domain error.');
    } catch (LeaveValidationException $e) {
        expect($e->code)->toBe('workflow_not_configured');
    }

    expect(NoMatchingConditionSetException::class)->toBeString();
});
