<?php

namespace App\Domain\Termination\Enums;

enum ClearanceItemStatus: string
{
    case Pending = 'pending';
    case Cleared = 'cleared';
    case Waived = 'waived';
    case NotApplicable = 'not_applicable';
    /** The obligation (e.g. an unreturned asset) is settled through a settlement deduction. */
    case Deducted = 'deducted';

    public function isResolved(): bool
    {
        return $this !== self::Pending;
    }
}
