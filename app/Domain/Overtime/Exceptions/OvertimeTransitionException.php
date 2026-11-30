<?php

namespace App\Domain\Overtime\Exceptions;

use Exception;

/**
 * Thrown when an action attempts a status transition the current state
 * does not permit (ARCHITECTURE.md §12: "invalid transitions are
 * rejected"). Used by both OvertimeAssignment and OvertimeResult
 * transitions — the $from/$to values are passed as plain strings so one
 * exception class covers both enums without a generic/union type.
 */
class OvertimeTransitionException extends Exception
{
    public function __construct(string $from, string $to, string $subject = 'overtime record')
    {
        parent::__construct(sprintf(
            'Cannot transition %s from "%s" to "%s".',
            $subject,
            $from,
            $to
        ));
    }
}
