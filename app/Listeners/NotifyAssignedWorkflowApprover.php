<?php

namespace App\Listeners;

use App\Domain\Notification\Services\NotificationDispatcher;
use App\Domain\Notification\Support\NotificationIntent;
use App\Domain\Workflow\Enums\ApproverResolutionStatus;
use App\Domain\Workflow\Enums\StepStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Events\WorkflowStepAssigned;
use Throwable;

/** Notifies only the user resolved for the current step, after its assignment commits. */
class NotifyAssignedWorkflowApprover
{
    public function handle(WorkflowStepAssigned $event): void
    {
        try {
            $instance = WorkflowInstance::query()
                ->where('company_id', $event->companyId)
                ->find($event->workflowInstanceId);

            if ($instance === null) {
                return;
            }

            $step = $instance->steps()->whereKey($event->stepId)->first();

            if ($step === null
                || $step->status !== StepStatus::Current
                || $step->resolution_status !== ApproverResolutionStatus::Resolved
                || (int) $step->resolved_approver_user_id !== $event->approverUserId) {
                return;
            }

            $definitionName = $instance->definition?->name ?? $instance->operation_type;

            app(NotificationDispatcher::class)->dispatch(new NotificationIntent(
                companyId: $event->companyId,
                eventType: 'workflow.step_assigned',
                title: 'لديك طلب بانتظار إجراءك',
                body: $definitionName.' — '.$step->name,
                sourceType: 'workflow_instance',
                sourceId: $event->workflowInstanceId,
                dedupeKey: 'workflow_step_assigned:'.$event->eventUuid,
            ), [$event->approverUserId]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
