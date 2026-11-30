<?php

namespace App\Domain\Workflow\Services;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Approval\ApproverResolver;
use App\Domain\Workflow\Enums\ApproverResolutionStatus;
use App\Domain\Workflow\Enums\StepStatus;
use App\Domain\Workflow\Enums\WorkflowActionType;
use App\Domain\Workflow\Enums\WorkflowState;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\UnauthorizedApproverException;
use App\Domain\Workflow\Exceptions\UnauthorizedCancellationException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Models\WorkflowInstanceAction;
use App\Domain\Workflow\Models\WorkflowInstanceStep;
use App\Domain\Workflow\WorkflowStateMachine;
use App\Events\WorkflowStepAssigned;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cohesive domain service for the generic actions on an EXISTING instance
 * (approve/reject/return/cancel). Kept as one class — not four Action
 * classes — because they share the same locking/validation/history
 * boilerplate around the same aggregate root (prompt §19: "do not create
 * a giant WorkflowService"; this is the narrower, justified exception:
 * these four operations ARE one cohesive responsibility, state transition
 * on a workflow instance, not "the entire system").
 *
 * Concurrency (docs/DECISIONS.md ADR-18): every method wraps its work in
 * DB::transaction() + lockForUpdate() on the workflow_instances row. Two
 * concurrent requests acting on the same instance serialize on that lock;
 * the second one re-reads the already-updated row and its current-step
 * check (WorkflowStepMismatchException) fails cleanly instead of
 * corrupting state. Pessimistic locking was chosen over an optimistic
 * version column because workflow actions are low-frequency,
 * human-approval operations where a short lock wait is an acceptable,
 * simple trade-off — not a high-throughput hot path.
 */
class WorkflowTransitionService
{
    public function __construct(
        private readonly WorkflowStateMachine $stateMachine,
        private readonly ApproverResolver $approverResolver,
    ) {}

    public function approve(WorkflowInstance $instance, User $actor, int $expectedStepOrder): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $actor, $expectedStepOrder) {
            $instance = $this->lockAndAssertStep($instance, $expectedStepOrder);
            $currentStep = $instance->currentStep();
            $this->assertActorIsResolvedApprover($instance, $currentStep, $actor);

            $currentStep->update([
                'status' => StepStatus::Approved,
                'acted_by' => $actor->id,
                'acted_at' => now(),
            ]);

            $nextStep = $instance->steps()
                ->where('step_order', '>', $currentStep->step_order)
                ->orderBy('step_order')
                ->first();

            // F-06 runtime guard: a final-approval flag on a step that still has later steps would let
            // the engine finish the request and silently skip them. Refuse (the transaction rolls the
            // step update back) instead of terminating early.
            if ($currentStep->is_final_approval && $nextStep !== null) {
                throw new InvalidWorkflowTransitionException(
                    "Step [{$currentStep->step_order}] is flagged as final approval but later steps remain; the definition is inconsistent and the request cannot be approved."
                );
            }

            $fromStatus = $instance->status;

            if ($nextStep === null) {
                $toStatus = WorkflowState::Approved;
                $this->stateMachine->assertCanTransition($fromStatus, $toStatus);
                $instance->update(['status' => $toStatus, 'current_step_order' => null]);
            } else {
                $toStatus = WorkflowState::PendingApproval;
                $this->stateMachine->assertCanTransition($fromStatus, $toStatus);
                $nextStep->update(['status' => StepStatus::Current]);
                $this->attemptResolution($nextStep);
                $instance->update(['status' => $toStatus, 'current_step_order' => $nextStep->step_order]);
                WorkflowStepAssigned::dispatchIfResolved($nextStep);
            }

            $this->recordAction($instance, $currentStep->id, WorkflowActionType::Approve, $actor, null, $fromStatus, $toStatus);

            return $instance->fresh(['steps', 'actions']);
        });
    }

    public function reject(WorkflowInstance $instance, User $actor, int $expectedStepOrder, string $reason): WorkflowInstance
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A rejection reason is required.');
        }

        return DB::transaction(function () use ($instance, $actor, $expectedStepOrder, $reason) {
            $instance = $this->lockAndAssertStep($instance, $expectedStepOrder);
            $currentStep = $instance->currentStep();
            $this->assertActorIsResolvedApprover($instance, $currentStep, $actor);

            $currentStep->update(['status' => StepStatus::Rejected, 'acted_by' => $actor->id, 'acted_at' => now()]);

            $fromStatus = $instance->status;
            $toStatus = WorkflowState::Rejected;
            $this->stateMachine->assertCanTransition($fromStatus, $toStatus);
            $instance->update(['status' => $toStatus, 'current_step_order' => null]);

            $this->recordAction($instance, $currentStep->id, WorkflowActionType::Reject, $actor, $reason, $fromStatus, $toStatus);

            return $instance->fresh(['steps', 'actions']);
        });
    }

    public function return(WorkflowInstance $instance, User $actor, int $expectedStepOrder, string $reason): WorkflowInstance
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A return reason is required.');
        }

        return DB::transaction(function () use ($instance, $actor, $expectedStepOrder, $reason) {
            $instance = $this->lockAndAssertStep($instance, $expectedStepOrder);
            $currentStep = $instance->currentStep();
            $this->assertActorIsResolvedApprover($instance, $currentStep, $actor);

            $currentStep->update(['status' => StepStatus::Returned, 'acted_by' => $actor->id, 'acted_at' => now()]);

            $fromStatus = $instance->status;
            $toStatus = WorkflowState::Returned;
            $this->stateMachine->assertCanTransition($fromStatus, $toStatus);
            $instance->update(['status' => $toStatus]);

            $this->recordAction($instance, $currentStep->id, WorkflowActionType::Return, $actor, $reason, $fromStatus, $toStatus);

            return $instance->fresh(['steps', 'actions']);
        });
    }

    /**
     * Resubmits a RETURNED instance after the requester corrected it (F-08).
     *
     * Only the requester (submitting user / the employee the request is for) or a holder of one of
     * $alsoAuthorizedBy may resubmit, and only while the instance is `returned`. Under the instance
     * row lock the approval chain is restarted from the first step: every step is reset to pending,
     * the first becomes current and its approver is re-resolved (the corrected request may route
     * differently, and earlier approvals no longer describe the edited content). The previous
     * decisions are NOT overwritten: the append-only action history keeps every approve/return with
     * its actor, reason and timestamps, and a new `submit` action records the resubmission.
     *
     * @param  list<string>  $alsoAuthorizedBy
     */
    public function resubmit(WorkflowInstance $instance, User $actor, ?string $note = null, array $alsoAuthorizedBy = []): WorkflowInstance
    {
        return DB::transaction(function () use ($instance, $actor, $note, $alsoAuthorizedBy) {
            /** @var WorkflowInstance $instance */
            $instance = WorkflowInstance::query()->lockForUpdate()->findOrFail($instance->id);

            if ($instance->status !== WorkflowState::Returned) {
                throw new InvalidWorkflowTransitionException('Only a returned request can be resubmitted.');
            }

            if ((int) $actor->company_id !== (int) $instance->company_id) {
                throw new UnauthorizedCancellationException('You cannot resubmit a request that belongs to another company.');
            }

            $subjectEmployeeId = $instance->subject?->getAttribute('employee_id');
            $isRequester = ($instance->created_by !== null && (int) $instance->created_by === (int) $actor->id)
                || ($subjectEmployeeId !== null && $actor->employee_id !== null && (int) $actor->employee_id === (int) $subjectEmployeeId);
            $delegated = collect($alsoAuthorizedBy)->contains(fn (string $key) => $actor->hasPermission($key, (int) $instance->company_id));

            if (! $isRequester && ! $delegated) {
                throw new UnauthorizedCancellationException('Only the requester can resubmit this request.');
            }

            $first = $instance->steps()->orderBy('step_order')->first();
            if ($first === null) {
                throw new InvalidWorkflowTransitionException('The instance has no steps and cannot be resubmitted.');
            }

            $fromStatus = $instance->status;
            $toStatus = WorkflowState::PendingApproval;
            $this->stateMachine->assertCanTransition($fromStatus, $toStatus);

            $instance->steps()->update([
                'status' => StepStatus::Pending->value, 'acted_by' => null, 'acted_at' => null,
                'resolution_status' => ApproverResolutionStatus::Unresolved->value,
                'resolved_approver_user_id' => null, 'resolution_error' => null,
            ]);
            $first->refresh();
            $first->update(['status' => StepStatus::Current->value]);
            $this->attemptResolution($first);

            WorkflowStepAssigned::dispatchIfResolved($first);

            $instance->update(['status' => $toStatus, 'current_step_order' => $first->step_order]);

            $this->recordAction($instance, $first->id, WorkflowActionType::Submit, $actor, $note ?: 'Resubmitted after correction', $fromStatus, $toStatus);

            return $instance->fresh(['steps', 'actions']);
        });
    }

    /**
     * Cancels an instance (F-03). Authority is enforced HERE, in the service layer, not only by the
     * controller/policy, so no caller can bypass it:
     *
     *  - the requester (the submitting user, or the employee the request is for) may cancel only while the instance is still in flight
     *    (draft/submitted/under_review/pending_approval/returned). An already-approved instance can
     *    only be cancelled by an administrator;
     *  - otherwise the actor needs the distinct administrative permission `workflow.instances.cancel`
     *    in the instance's company, or one of $alsoAuthorizedBy (a domain permission, such as
     *    `leave.requests.cancel`, supplied by a business module that has its own cancellation rules);
     *  - `workflow.instances.act` (approve/reject/return) NEVER implies cancel authority, and being
     *    the resolved approver of the current step does not either;
     *  - the actor must belong to the instance's company (platform administrators excepted).
     *
     * Under the instance row lock, the instance moves to Cancelled, every still-open step is closed
     * (no step may remain `current`), and the actor/reason are written to the append-only action
     * history plus the audit log. The business subject is NOT touched here: callers that own a
     * subject (e.g. LeaveApprovalCoordinator) cancel it in the same transaction.
     *
     * @param  list<string>  $alsoAuthorizedBy
     *
     * @throws UnauthorizedCancellationException
     */
    public function cancel(WorkflowInstance $instance, User $actor, string $reason, array $alsoAuthorizedBy = []): WorkflowInstance
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A cancellation reason is required.');
        }

        return DB::transaction(function () use ($instance, $actor, $reason, $alsoAuthorizedBy) {
            /** @var WorkflowInstance $instance */
            $instance = WorkflowInstance::query()->lockForUpdate()->findOrFail($instance->id);

            $this->assertActorMayCancel($instance, $actor, $alsoAuthorizedBy);

            $fromStatus = $instance->status;
            $toStatus = WorkflowState::Cancelled;
            $this->stateMachine->assertCanTransition($fromStatus, $toStatus);

            // Close every open step so a cancelled instance never keeps a "current" step.
            $instance->steps()
                ->whereIn('status', [StepStatus::Current->value, StepStatus::Pending->value])
                ->update(['status' => StepStatus::Skipped->value]);

            $instance->update(['status' => $toStatus, 'current_step_order' => null, 'completed_at' => now()]);

            $this->recordAction($instance, null, WorkflowActionType::Cancel, $actor, $reason, $fromStatus, $toStatus);

            AuditLog::query()->create([
                'company_id' => $instance->company_id,
                'actor_user_id' => $actor->id,
                'operation' => 'workflow.instance.cancelled',
                'entity_type' => 'workflow_instance',
                'entity_id' => $instance->id,
                'old_values' => ['status' => $fromStatus->value],
                'new_values' => ['status' => $toStatus->value, 'reason' => $reason],
            ]);

            return $instance->fresh(['steps', 'actions']);
        });
    }

    /** @param  list<string>  $alsoAuthorizedBy */
    private function assertActorMayCancel(WorkflowInstance $instance, User $actor, array $alsoAuthorizedBy): void
    {
        if ((int) $actor->company_id !== (int) $instance->company_id) {
            throw new UnauthorizedCancellationException('You cannot cancel a request that belongs to another company.');
        }

        $companyId = (int) $instance->company_id;
        $admin = $actor->hasPermission('workflow.instances.cancel', $companyId)
            || collect($alsoAuthorizedBy)->contains(fn (string $key) => $actor->hasPermission($key, $companyId));

        if ($admin) {
            return;
        }

        $subjectEmployeeId = $instance->subject?->getAttribute('employee_id');
        $isRequester = ($instance->created_by !== null && (int) $instance->created_by === (int) $actor->id)
            || ($subjectEmployeeId !== null && $actor->employee_id !== null && (int) $actor->employee_id === (int) $subjectEmployeeId);

        $requesterMayCancel = $isRequester
            && in_array($instance->status, [
                WorkflowState::Draft, WorkflowState::Submitted, WorkflowState::UnderReview,
                WorkflowState::PendingApproval, WorkflowState::Returned,
            ], true);

        if (! $requesterMayCancel) {
            throw new UnauthorizedCancellationException('You are not allowed to cancel this request.');
        }
    }

    /**
     * Locks the instance row, re-fetches it, and asserts the caller's
     * expected step is still the actual current step — the core
     * concurrency/staleness guard (prompt §21).
     *
     * @throws WorkflowStepMismatchException
     */
    private function lockAndAssertStep(WorkflowInstance $instance, int $expectedStepOrder): WorkflowInstance
    {
        /** @var WorkflowInstance $locked */
        $locked = WorkflowInstance::query()->lockForUpdate()->findOrFail($instance->id);

        if ($locked->current_step_order !== $expectedStepOrder) {
            throw new WorkflowStepMismatchException(
                "Expected current step [{$expectedStepOrder}] but instance [{$locked->id}] is now at step [{$locked->current_step_order}]. "
                .'This instance may have already been acted on.'
            );
        }

        // The instance must already be in a non-terminal state for any
        // action to be valid at all; the specific from->to check happens
        // per-action via WorkflowStateMachine::assertCanTransition().
        if ($locked->status->isTerminal()) {
            throw new WorkflowStepMismatchException(
                "Workflow instance [{$locked->id}] is already in a terminal state [{$locked->status->value}]."
            );
        }

        return $locked;
    }

    /**
     * Re-attempts approver resolution for the CURRENT step (e.g. after an organizational fix). Never
     * changes an already-resolved step, never advances the workflow.
     */
    public function retryResolution(WorkflowInstance $instance): WorkflowInstance
    {
        return DB::transaction(function () use ($instance) {
            $locked = WorkflowInstance::query()->lockForUpdate()->findOrFail($instance->id);
            $step = $locked->status->isTerminal() ? null : $locked->currentStep();

            if ($step === null) {
                throw new WorkflowStepMismatchException('This instance has no current step to resolve.');
            }

            $wasResolved = $step->resolution_status === ApproverResolutionStatus::Resolved;

            if (! $wasResolved) {
                $this->attemptResolution($step);

                if ($step->fresh()->resolution_status === ApproverResolutionStatus::Resolved) {
                    WorkflowStepAssigned::dispatchIfResolved($step->fresh());
                }
            }

            return $locked->fresh(['steps', 'actions']);
        });
    }

    /**
     * Server-side gate for every decision. Fail closed: the step must be Resolved, the actor must be
     * exactly that resolved user, and nobody may decide on a request that belongs to their own employee
     * record. Holding the generic `workflow.instances.act` permission is necessary but never sufficient.
     */
    private function assertActorIsResolvedApprover(WorkflowInstance $instance, WorkflowInstanceStep $step, User $actor): void
    {
        if ($step->resolution_status !== ApproverResolutionStatus::Resolved || $step->resolved_approver_user_id === null) {
            throw new ApproverNotResolvedException(
                "Step [{$step->step_order}] has no resolved approver ({$step->resolution_status->value}); it cannot be acted on until the organizational data or the workflow configuration is fixed."
            );
        }

        if (in_array($step->approver_strategy_type, ['direct_manager', 'department_manager'], true)) {
            // A stored manager assignment must not outlive the employee's current reporting line.
            $resolution = $this->approverResolver->resolve($step);

            if ($resolution->status !== ApproverResolutionStatus::Resolved || $resolution->resolvedUserId === null) {
                throw new ApproverNotResolvedException(
                    "Step [{$step->step_order}] no longer has a valid manager approver; it cannot be acted on until the organizational data is fixed."
                );
            }

            if ((int) $step->resolved_approver_user_id !== (int) $resolution->resolvedUserId) {
                if ((int) $resolution->resolvedUserId !== (int) $actor->id) {
                    throw new UnauthorizedApproverException('You are not the approver currently assigned to this workflow step.');
                }

                $step->update([
                    'resolution_status' => $resolution->status,
                    'resolved_approver_user_id' => $resolution->resolvedUserId,
                    'resolution_error' => null,
                ]);
                WorkflowStepAssigned::dispatchIfResolved($step->fresh());
                $step->refresh();
            }
        }

        if ((int) $step->resolved_approver_user_id !== (int) $actor->id) {
            throw new UnauthorizedApproverException('You are not the approver assigned to the current step of this request.');
        }

        $subject = $instance->subject;
        $subjectEmployeeId = $subject instanceof Employee ? $subject->id : $subject?->getAttribute('employee_id');

        if ($subjectEmployeeId !== null && $actor->employee_id !== null && (int) $actor->employee_id === (int) $subjectEmployeeId) {
            throw new UnauthorizedApproverException('You cannot decide on a request that belongs to your own employee record.');
        }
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

    private function recordAction(
        WorkflowInstance $instance,
        ?int $stepId,
        WorkflowActionType $action,
        User $actor,
        ?string $reason,
        WorkflowState $from,
        WorkflowState $to,
    ): void {
        WorkflowInstanceAction::query()->create([
            'workflow_instance_id' => $instance->id,
            'workflow_instance_step_id' => $stepId,
            'action' => $action,
            'actor_user_id' => $actor->id,
            'reason' => $reason,
            'from_status' => $from->value,
            'to_status' => $to->value,
        ]);
    }
}
