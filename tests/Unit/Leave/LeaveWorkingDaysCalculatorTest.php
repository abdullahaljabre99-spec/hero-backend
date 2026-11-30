<?php

use App\Domain\Leave\Services\HolidayLookup;
use App\Domain\Leave\Services\LeaveWorkingDaysCalculator;
use App\Domain\Leave\Services\NullWeeklyRestDayPolicy;
use Carbon\Carbon;

/**
 * Unit-level: no database, HolidayLookup faked in-memory so the calculator's
 * pure day-counting logic is verified independently of any real holidays
 * table shape.
 */
function fakeHolidayLookup(array $holidayDates): HolidayLookup
{
    return new class($holidayDates) implements HolidayLookup
    {
        public function __construct(private array $dates) {}

        public function isHoliday(int $companyId, Carbon $date): bool
        {
            return in_array($date->toDateString(), $this->dates, true);
        }
    };
}

it('counts every calendar day inclusive when there are no holidays', function () {
    $calculator = new LeaveWorkingDaysCalculator(fakeHolidayLookup([]), new NullWeeklyRestDayPolicy);

    $days = $calculator->calculate(1, 1, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-03'));

    expect($days)->toBe(3.0);
});

it('excludes company holidays from the count', function () {
    $calculator = new LeaveWorkingDaysCalculator(fakeHolidayLookup(['2026-10-02']), new NullWeeklyRestDayPolicy);

    $days = $calculator->calculate(1, 1, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-03'));

    expect($days)->toBe(2.0);
});

it('applies a half day at the start of the range', function () {
    $calculator = new LeaveWorkingDaysCalculator(fakeHolidayLookup([]), new NullWeeklyRestDayPolicy);

    $days = $calculator->calculate(1, 1, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-02'), halfDayStart: true);

    expect($days)->toBe(1.5);
});

it('applies a half day at the end of the range', function () {
    $calculator = new LeaveWorkingDaysCalculator(fakeHolidayLookup([]), new NullWeeklyRestDayPolicy);

    $days = $calculator->calculate(1, 1, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-02'), halfDayEnd: true);

    expect($days)->toBe(1.5);
});

it('treats a single-day half-day request as 0.5', function () {
    $calculator = new LeaveWorkingDaysCalculator(fakeHolidayLookup([]), new NullWeeklyRestDayPolicy);

    $days = $calculator->calculate(1, 1, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-01'), halfDayStart: true, halfDayEnd: true);

    expect($days)->toBe(0.5);
});
