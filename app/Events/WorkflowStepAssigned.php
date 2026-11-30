<?php

namespace App\Events;

use App\Domain\Workflow\Enums\ApproverResolutionStatus;
use App\Domain\Workflow\Enums\StepStatus;
use App\Domain\Workflow\Models\WorkflowInstanceStep;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/** A workflow step became actionable for its resolved company user. */
class WorkflowStepAssigned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $companyId,
        public readonly int $workflowInstanceId,
        public readonly int $stepId,
        public readonly int $approverUserId,
        public readonly string $eventUuid,
    ) {}

    public static function dispatchIfResolved(WorkflowInstanceStep $step): void
    {
        $step->loadMissing('instance');

        if ($step->status !== StepStatus::Current
            || $step->resolution_status !== ApproverResolutionStatus::Resolved
            || $step->resolved_approver_user_id === null
            || $step->instance === null) {
            return;
        }

        event(new self(
            companyId: (int) $step->instance->company_id,
            workflowInstanceId: (int) $step->workflow_instance_id,
            stepId: (int) $step->id,
            approverUserId: (int) $step->resolved_approver_user_id,
            eventUuid: (string) Str::uuid(),
        ));
    }
}
