<?php

namespace App\Domain\Leave\Exceptions;

use App\Domain\Leave\Enums\LeaveRequestStatus;
use Exception;

/**
 * Thrown when an action attempts a status transition the current state does
 * not permit (ARCHITECTURE.md §12: "invalid transitions are rejected").
 */
class LeaveTransitionException extends Exception
{
    public function __construct(LeaveRequestStatus $from, LeaveRequestStatus $to)
    {
        parent::__construct(sprintf(
            'Cannot transition leave request from "%s" to "%s".',
            $from->value,
            $to->value
        ));
    }
}
