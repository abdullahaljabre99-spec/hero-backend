<?php

namespace App\Application\Actions\Workflow;

use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Approval\ApproverResolver;
use App\Domain\Workflow\Enums\ApproverResolutionStatus;
use App\Domain\Workflow\Enums\StepStatus;
use App\Domain\Workflow\Enums\WorkflowActionType;
use App\Domain\Workflow\Enums\WorkflowState;
use App\Domain\Workflow\Exceptions\InvalidWorkflowDefinitionException;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Models\WorkflowInstanceAction;
use App\Domain\Workflow\Models\WorkflowInstanceStep;
use App\Domain\Workflow\Services\ConditionSetSelector;
use App\Domain\Workflow\Services\WorkflowDefinitionValidator;
use App\Events\WorkflowStepAssigned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Starts a workflow instance for a given definition + subject, per
 * docs/WORKFLOWS.md §6 (Snapshotting). This is the ONLY place instance
 * steps are created — by copying the matched condition set's
 * workflow_definition_steps rows, never referenced live afterward.
 */
class StartWorkflowInstanceAction
{
    public function __construct(
        private readonly ConditionSetSelector $conditionSetSelector,
        private readonly ApproverResolver $approverResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $context  runtime values for condition matching (e.g. ['amount' => 6000])
     */
    public function execute(
        WorkflowDefinition $definition,
        Model $subject,
        User $actor,
        array $context = [],
    ): WorkflowInstance {
        return DB::transaction(function () use ($definition, $subject, $actor, $context) {
            $conditionSet = $this->conditionSetSelector->select($definition, $context);
            $definitionSteps = $conditionSet->steps()->get();

            // Runtime defense in depth (F-06): never start an instance from a structurally invalid
            // condition set (no steps would auto-approve; a premature final flag would skip approvals).
            $problems = app(WorkflowDefinitionValidator::class)->validateSteps(
                $definitionSteps->map(fn ($step) => [
                    'step_order' => $step->step_order,
                    'is_final_approval' => (bool) $step->is_final_approval,
                ])->all(),
            );
            if ($problems !== []) {
                throw new InvalidWorkflowDefinitionException(
                    "Workflow definition [{$definition->id}] cannot be used: ".implode(' ', $problems)
                );
            }

            // 'submitted' is the ACTION recorded in history below, not a
            // resting status this instance sits in — a newly-created
            // instance either already has a current step awaiting action
            // (resting status: pending_approval) or, in the edge case of a
            // condition set with zero steps, nothing left to approve at all
            // (resting status: approved).
            $restingStatus = $definitionSteps->isEmpty() ? WorkflowState::Approved : WorkflowState::PendingApproval;

            $instance = WorkflowInstance::query()->create([
                'company_id' => $definition->company_id,
                'workflow_definition_id' => $definition->id,
                'workflow_condition_set_id' => $conditionSet->id,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'operation_type' => $definition->operation_type,
                'status' => $restingStatus,
                'current_step_order' => $definitionSteps->first()?->step_order,
                'created_by' => $actor->id,
                'started_at' => now(),
            ]);

            foreach ($definitionSteps as $definitionStep) {
                $isFirst = $definitionStep->step_order === $definitionSteps->first()->step_order;

                $step = $instance->steps()->create([
                    'step_order' => $definitionStep->step_order,
                    'name' => $definitionStep->name,
                    'approver_strategy_type' => $definitionStep->approver_strategy_type,
                    'approver_strategy_config' => $definitionStep->approver_strategy_config,
                    'is_final_approval' => $definitionStep->is_final_approval,
                    'status' => $isFirst ? StepStatus::Current : StepStatus::Pending,
                ]);

                if ($isFirst) {
                    $this->attemptResolution($step);
                }
            }

            WorkflowInstanceAction::query()->create([
                'workflow_instance_id' => $instance->id,
                'workflow_instance_step_id' => null,
                'action' => WorkflowActionType::Submit,
                'actor_user_id' => $actor->id,
                'from_status' => null,
                'to_status' => WorkflowState::Submitted->value,
            ]);

            if ($definitionSteps->isNotEmpty()) {
                WorkflowStepAssigned::dispatchIfResolved($instance->currentStep());
            }

            return $instance->fresh(['steps', 'actions']);
        });
    }

    private function attemptResolution(WorkflowInstanceStep $step): void
    {
        $resolution = $this->approverResolver->resolve($step);

        $step->update([
            'resolution_status' => $resolution->status,
            'resolved_approver_user_id' => $resolution->resolvedUserId,
            'resolution_error' => $resolution->status === ApproverResolutionStatus::Resolved ? null : $resolution->error,
        ]);
    }
}
