<?php

namespace App\Domain\Payroll\Exceptions;

use Exception;

/**
 * docs/MODULES.md §20 / docs/WORKFLOWS.md §28: "closed payroll requires
 * retroactive correction" is the documented example error message for
 * this exact situation — used verbatim as this exception's default
 * message so the API surfaces the documented cause and action, not a
 * generic error (docs/WORKFLOWS.md §28 "Generic validation/error
 * messages... avoid generic messages when the cause is known").
 */
class PayrollLockedException extends Exception
{
    public $code;

    public function __construct(string $message = 'This payroll period is closed.', string $code = 'payroll_period_closed')
    {
        parent::__construct($message);

        $this->code = $code;
    }

    public static function closedPeriod(): self
    {
        return new self(
            'This payroll period is closed. Closed payroll requires a retroactive correction; it cannot be edited, deleted, or recalculated directly.',
            'payroll_period_closed'
        );
    }
}
