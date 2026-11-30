<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Models\PayrollPeriod;

/**
 * ADR-29 target-open-payroll resolution: the earliest payroll period of
 * the SAME company that is still `open` and starts after the original
 * period ends. Periods that are in_review/approved/closed are never
 * candidates (they are locked or about to be — PayrollLockService
 * semantics are respected, not bypassed). Nothing here reads or writes
 * the original period's records.
 */
class RetroactiveTargetResolver
{
    public function resolve(PayrollPeriod $original): ?PayrollPeriod
    {
        return PayrollPeriod::forCompany($original->company_id)
            ->where('status', PayrollPeriodStatus::Open->value)
            ->where('start_date', '>', $original->end_date->toDateString())
            ->orderBy('start_date')
            ->orderBy('id')
            ->first();
    }
}
