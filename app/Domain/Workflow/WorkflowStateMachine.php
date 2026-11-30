<?php

namespace App\Domain\Workflow;

use App\Domain\Workflow\Enums\WorkflowState;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;

/**
 * Generic, engine-owned state adjacency map. This is the ONE place valid
 * transitions are defined — nothing else in the engine mutates
 * WorkflowInstance::status without going through here (prompt §9).
 *
 * Not every workflow must use every state (prompt §9): a business module
 * that never uses 'executed', for example, simply never transitions into
 * it — the map still allows it generically without forcing its use.
 */
final class WorkflowStateMachine
{
    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        'draft' => ['submitted', 'cancelled'],
        'submitted' => ['under_review', 'pending_approval', 'rejected', 'cancelled'],
        'under_review' => ['under_review', 'pending_approval', 'returned', 'rejected', 'cancelled'],
        'pending_approval' => ['pending_approval', 'approved', 'rejected', 'returned', 'cancelled'],
        'returned' => ['submitted', 'under_review', 'pending_approval', 'cancelled'],
        'approved' => ['executed', 'completed', 'cancelled'],
        'executed' => ['completed'],
        'completed' => ['closed'],
        'rejected' => [],
        'cancelled' => [],
        'closed' => [],
    ];

    public function canTransition(WorkflowState $from, WorkflowState $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$from->value] ?? [], true);
    }

    /**
     * @throws InvalidWorkflowTransitionException
     */
    public function assertCanTransition(WorkflowState $from, WorkflowState $to): void
    {
        if (! $this->canTransition($from, $to)) {
            throw new InvalidWorkflowTransitionException(
                "Cannot transition workflow from [{$from->value}] to [{$to->value}]."
            );
        }
    }
}
