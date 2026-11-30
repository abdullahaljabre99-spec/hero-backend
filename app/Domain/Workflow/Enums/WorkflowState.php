<?php

namespace App\Domain\Workflow\Enums;

enum WorkflowState: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case Executed = 'executed';
    case Completed = 'completed';
    case Closed = 'closed';

    /** States after which no further action is possible. */
    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Rejected,
            self::Cancelled,
            self::Completed,
            self::Closed,
        ], true);
    }
}
