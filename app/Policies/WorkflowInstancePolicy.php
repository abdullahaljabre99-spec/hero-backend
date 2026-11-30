<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Policies\Concerns\EnforcesOperationPermissions;

class WorkflowInstancePolicy
{
    use EnforcesOperationPermissions;

    /** Listing instances is an administrative read: it needs an explicit workflow permission. */
    public function viewAny(User $user): bool
    {
        return $this->canOperate($user, 'workflow.instances.view', null, false);
    }

    public function view(User $user, WorkflowInstance $instance): bool
    {
        return $this->canOperate(
            $user,
            'workflow.instances.view',
            $instance->company_id,
            false
        );
    }

    /**
     * Whether $user is permitted to perform SOME workflow action
     * (approve/reject/return/cancel) on this instance at all. Whether the
     * SPECIFIC action is valid for the instance's current state/step is a
     * separate concern enforced by WorkflowTransitionService, not this
     * policy — authorization and state-machine validity are deliberately
     * not conflated.
     */
    public function act(User $user, WorkflowInstance $instance): bool
    {
        return $this->canOperate($user, 'workflow.instances.act', $instance->company_id, false);
    }

    /**
     * Cancellation is its own authority (F-03): `workflow.instances.act` does NOT imply it. The
     * requester may cancel their own in-flight request; anyone else needs the explicit
     * `workflow.instances.cancel` permission. The service layer re-enforces this invariant.
     */
    public function cancel(User $user, WorkflowInstance $instance): bool
    {
        if ($this->canOperate($user, 'workflow.instances.cancel', $instance->company_id, false)) {
            return true;
        }

        if ((int) $user->company_id !== (int) $instance->company_id) {
            return false;
        }

        $subjectEmployeeId = $instance->subject?->getAttribute('employee_id');

        return ($instance->created_by !== null && (int) $instance->created_by === (int) $user->id)
            || ($subjectEmployeeId !== null && $user->employee_id !== null && (int) $user->employee_id === (int) $subjectEmployeeId);
    }
}
