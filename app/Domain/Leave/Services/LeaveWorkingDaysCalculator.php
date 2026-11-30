<?php

namespace App\Domain\Leave\Services;

use Carbon\Carbon;

/**
 * docs/WORKFLOWS.md §137-145 "Working-day calculations", docs/MODULES.md §15
 * "half-day" configurable rule.
 *
 * Counts calendar days between start/end inclusive, excludes company holidays
 * (via HolidayLookup) and weekly rest days (via WeeklyRestDayPolicy), then
 * applies half-day adjustments at the boundaries. See HolidayLookup/
 * WeeklyRestDayPolicy docblocks for the documented scope of what this can
 * and cannot verify without Shift/WorkSchedule source.
 */
class LeaveWorkingDaysCalculator
{
    public function __construct(
        private readonly HolidayLookup $holidayLookup,
        private readonly WeeklyRestDayPolicy $weeklyRestDayPolicy,
    ) {}

    public function calculate(
        int $companyId,
        int $employeeId,
        Carbon $startDate,
        Carbon $endDate,
        bool $halfDayStart = false,
        bool $halfDayEnd = false,
    ): float {
        $days = 0.0;
        $cursor = $startDate->copy();

        while ($cursor->lte($endDate)) {
            if (! $this->isExcludedDay($companyId, $employeeId, $cursor)) {
                $days += $this->weightForDate($cursor, $startDate, $endDate, $halfDayStart, $halfDayEnd);
            }

            $cursor->addDay();
        }

        return round($days, 2);
    }

    private function isExcludedDay(int $companyId, int $employeeId, Carbon $date): bool
    {
        return $this->holidayLookup->isHoliday($companyId, $date)
            || $this->weeklyRestDayPolicy->isWeeklyRestDay($companyId, $employeeId, $date);
    }

    private function weightForDate(
        Carbon $date,
        Carbon $startDate,
        Carbon $endDate,
        bool $halfDayStart,
        bool $halfDayEnd,
    ): float {
        if ($halfDayStart && $date->isSameDay($startDate)) {
            return 0.5;
        }

        if ($halfDayEnd && $date->isSameDay($endDate)) {
            return 0.5;
        }

        return 1.0;
    }
}
