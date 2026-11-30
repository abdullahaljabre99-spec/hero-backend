<?php

namespace App\Domain\Leave\Services;

use Carbon\Carbon;

/**
 * Boundary interface for "is this date a weekly rest day for this employee".
 * docs/DATABASE.md §12/§13 describe `shifts.workdays` and per-employee
 * schedule assignments as the source of truth, but the Shift/WorkSchedule/
 * EmployeeScheduleAssignment model and migration source was not supplied in
 * this chat's evidence (only table names, from PHASE6_IMPLEMENTATION_REPORT.md
 * §1). Which days are the weekly rest days differs by company/region and is
 * exactly the kind of business rule CLAUDE.md §56 prohibits inventing.
 *
 * NullWeeklyRestDayPolicy (bound by default) always returns false — i.e. no
 * date is excluded as a weekly rest day, so leave day-counts never silently
 * under-count. See LeaveWorkingDaysCalculator's docblock and
 * PHASE_7_IMPLEMENTATION_REPORT.md for the documented consequence.
 */
interface WeeklyRestDayPolicy
{
    public function isWeeklyRestDay(int $companyId, int $employeeId, Carbon $date): bool;
}
