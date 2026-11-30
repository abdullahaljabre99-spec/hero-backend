<?php

namespace App\Application\Actions\HrService;

use App\Application\Actions\Workflow\StartWorkflowInstanceAction;
use App\Domain\HrService\Enums\ServiceRequestStatus;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\HrService\Models\ServiceRequestEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Enums\ApproverResolutionStatus;
use App\Domain\Workflow\Enums\StepStatus;
use App\Domain\Workflow\Enums\WorkflowState;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\UnauthorizedApproverException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Connects configured HR service catalog items to the shared workflow engine. */
class ServiceRequestWorkflowCoordinator
{
    public const OPERATION = 'hr_service_request';

    public function __construct(
        private readonly TransitionServiceRequestAction $actions,
        private readonly StartWorkflowInstanceAction $start,
        private readonly WorkflowTransitionService $transitions,
    ) {}

    public function submit(ServiceRequest $request, User $actor): ServiceRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $locked = $this->lockRequest($request);
            $submitted = $this->actions->submit($locked, $actor->id);

            if ($locked->workflow_instance_id !== null) {
                $instance = $this->instance($locked);
                $this->transitions->resubmit($instance, $actor);

                return $submitted->fresh();
            }

            $item = ServiceCatalogItem::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->findOrFail($locked->service_catalog_item_id);

            if ($item->workflow_definition_id === null) {
                return $submitted->fresh();
            }

            $definition = WorkflowDefinition::withoutGlobalScopes()
                ->where('company_id', $locked->company_id)
                ->where('operation_type', self::OPERATION)
                ->where('status', 'active')
                ->find($item->workflow_definition_id);

            if ($definition === null) {
                throw ValidationException::withMessages([
                    'workflow_definition_id' => 'The selected HR service workflow is no longer active in this company.',
                ]);
            }

            $instance = $this->start->execute($definition, $submitted, $actor);
            $submitted->forceFill(['workflow_instance_id' => $instance->id])->save();

            return $submitted->fresh();
        });
    }

    public function startReview(ServiceRequest $request, User $actor): ServiceRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $locked = $this->lockRequest($request);

            if ($locked->workflow_instance_id !== null) {
                $this->assertAssignedApprover($this->instance($locked), $actor);
            }

            return $this->actions->startReview($locked, $actor->id);
        });
    }

    public function approve(ServiceRequest $request, User $actor, ?string $reason, ?int $expectedStepOrder): ServiceRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason, $expectedStepOrder) {
            $locked = $this->lockRequest($request);

            if ($locked->workflow_instance_id === null) {
                return $this->actions->approve($locked, $actor->id, $reason);
            }

            $this->ensureReviewStarted($locked, $actor);
            $instance = $this->transitions->approve(
                $this->instance($locked), $actor, $this->expectedStepOrder($expectedStepOrder),
            );

            if ($instance->status !== WorkflowState::Approved) {
                $this->recordIntermediateApproval($locked, $actor, (int) $expectedStepOrder);

                return $locked->fresh();
            }

            return $this->actions->approve($locked, $actor->id, $reason);
        });
    }

    public function reject(ServiceRequest $request, User $actor, string $reason, ?int $expectedStepOrder): ServiceRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason, $expectedStepOrder) {
            $locked = $this->lockRequest($request);

            if ($locked->workflow_instance_id !== null) {
                $this->ensureReviewStarted($locked, $actor);
                $this->transitions->reject(
                    $this->instance($locked), $actor, $this->expectedStepOrder($expectedStepOrder), $reason,
                );
            }

            return $this->actions->reject($locked, $actor->id, $reason);
        });
    }

    public function returnForChanges(ServiceRequest $request, User $actor, string $reason, ?int $expectedStepOrder): ServiceRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason, $expectedStepOrder) {
            $locked = $this->lockRequest($request);

            if ($locked->workflow_instance_id !== null) {
                $this->ensureReviewStarted($locked, $actor);
                $this->transitions->return(
                    $this->instance($locked), $actor, $this->expectedStepOrder($expectedStepOrder), $reason,
                );
            }

            return $this->actions->returnForChanges($locked, $actor->id, $reason);
        });
    }

    public function cancel(ServiceRequest $request, User $actor, ?string $reason): ServiceRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason) {
            $locked = $this->lockRequest($request);
            $cancelled = $this->actions->cancel($locked, $actor->id, $reason);

            if ($locked->workflow_instance_id !== null) {
                $instance = $this->instance($locked);
                if (! $instance->status->isTerminal()) {
                    $this->transitions->cancel($instance, $actor, trim((string) $reason) ?: 'Cancelled by requester.');
                }
            }

            return $cancelled;
        });
    }

    private function lockRequest(ServiceRequest $request): ServiceRequest
    {
        return ServiceRequest::withoutGlobalScopes()
            ->where('company_id', $request->company_id)
            ->lockForUpdate()
            ->findOrFail($request->id);
    }

    private function instance(ServiceRequest $request): WorkflowInstance
    {
        return WorkflowInstance::withoutGlobalScopes()
            ->where('company_id', $request->company_id)
            ->findOrFail($request->workflow_instance_id);
    }

    private function assertAssignedApprover(WorkflowInstance $instance, User $actor): void
    {
        $step = $instance->currentStep();

        if ($step === null || $step->status !== StepStatus::Current) {
            throw new WorkflowStepMismatchException('The HR service workflow has no current approval step.');
        }

        if ($step->resolution_status !== ApproverResolutionStatus::Resolved || $step->resolved_approver_user_id === null) {
            throw new ApproverNotResolvedException('The current HR service workflow step has no resolved approver.');
        }

        if ((int) $step->resolved_approver_user_id !== (int) $actor->id) {
            throw new UnauthorizedApproverException('You are not the approver assigned to the current HR service step.');
        }
    }

    private function ensureReviewStarted(ServiceRequest $request, User $actor): void
    {
        if ($request->status === ServiceRequestStatus::Submitted) {
            $this->assertAssignedApprover($this->instance($request), $actor);
            $this->actions->startReview($request, $actor->id);
            $request->refresh();
        }
    }

    private function expectedStepOrder(?int $expectedStepOrder): int
    {
        if ($expectedStepOrder === null || $expectedStepOrder < 1) {
            throw ValidationException::withMessages([
                'expected_step_order' => 'The current workflow step order is required for this decision.',
            ]);
        }

        return $expectedStepOrder;
    }

    private function recordIntermediateApproval(ServiceRequest $request, User $actor, int $stepOrder): void
    {
        ServiceRequestEvent::create([
            'company_id' => $request->company_id,
            'service_request_id' => $request->id,
            'event_type' => 'approval_step_approved',
            'from_status' => $request->status->value,
            'to_status' => $request->status->value,
            'actor_user_id' => $actor->id,
            'notes' => "Approval step {$stepOrder} approved; the request continues to the next step.",
        ]);
    }
}
