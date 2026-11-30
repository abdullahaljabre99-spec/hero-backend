<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Exceptions\PayrollTransitionException;
use App\Domain\Payroll\Models\PayrollPeriod;

/**
 * Reopening remains disabled because the approved requirements available to
 * this implementation establish retroactive correction as the post-closure
 * path and no approved exception is established for this execution.
 */
class ReopenPayrollPeriodAction
{
    /** @throws PayrollTransitionException */
    public function execute(PayrollPeriod $period, int $reopenedByUserId, string $reason): PayrollPeriod
    {
        $current = $period->status instanceof PayrollPeriodStatus
            ? $period->status
            : PayrollPeriodStatus::from($period->status);

        // Keep the legacy action entry point fail-closed too, so direct callers
        // cannot bypass the controller policy or the model's closed-row guard.
        throw new PayrollTransitionException($current->value, PayrollPeriodStatus::Open->value);
    }
}
