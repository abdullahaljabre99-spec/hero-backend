<?php

namespace App\Domain\Workflow\Enums;

enum WorkflowActionType: string
{
    case Submit = 'submit';
    case Approve = 'approve';
    case Reject = 'reject';
    case Return = 'return';
    case Cancel = 'cancel';
    case Execute = 'execute';
    case Close = 'close';

    /** Whether this action type requires a non-empty reason to be recorded. */
    public function requiresReason(): bool
    {
        return in_array($this, [self::Reject, self::Return, self::Cancel], true);
    }
}
