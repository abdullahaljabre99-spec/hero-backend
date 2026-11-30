<?php

namespace App\Domain\Payroll\Exceptions;

use Exception;

/**
 * Mirrors App\Domain\Overtime\Exceptions\OvertimeTransitionException
 * exactly — thrown when an action attempts a payroll-period status
 * transition the current state does not permit.
 */
class PayrollTransitionException extends Exception
{
    public function __construct(string $from, string $to, string $subject = 'payroll period')
    {
        parent::__construct(sprintf('Cannot transition %s from "%s" to "%s".', $subject, $from, $to));
    }
}
