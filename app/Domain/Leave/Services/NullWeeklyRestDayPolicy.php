<?php

namespace App\Domain\Leave\Services;

use Carbon\Carbon;

/**
 * Honest placeholder — mirrors NullApproverResolver's documented pattern
 * (docs reference: Phase 4/5 evidence). Never fakes shift-aware weekly rest
 * day resolution; always answers "not a rest day" so downstream day-counts
 * are a safe (non-under-counting) default until the real Shift/WorkSchedule
 * data is wired in as a concrete WeeklyRestDayPolicy implementation.
 */
class NullWeeklyRestDayPolicy implements WeeklyRestDayPolicy
{
    public function isWeeklyRestDay(int $companyId, int $employeeId, Carbon $date): bool
    {
        return false;
    }
}
