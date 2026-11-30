<?php

namespace App\Domain\Workflow\Approval;

use App\Domain\Workflow\Models\WorkflowInstanceStep;

/**
 * Default binding for Phase 4. Deliberately never resolves anyone — it
 * would be dishonest (prompt: "never fake functionality") to pretend
 * resolution succeeded when there is no Employee/Organization data to
 * resolve against. Every step therefore stays 'unresolved' until a real
 * resolver is bound by a later phase.
 */
final class NullApproverResolver implements ApproverResolver
{
    public function resolve(WorkflowInstanceStep $step): ApproverResolution
    {
        return ApproverResolution::unresolved(
            'No approver resolver is configured for strategy ['.$step->approver_strategy_type.']. '
            .'This is expected until the module providing that strategy (e.g. Employee Core) is implemented.'
        );
    }
}
