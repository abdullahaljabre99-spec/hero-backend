<?php

namespace App\Domain\Leave\Services;

use Carbon\Carbon;

/**
 * Boundary interface so LeaveWorkingDaysCalculator does not hard-couple to
 * the Attendance module's Holiday model internals, which were not supplied
 * as source in this chat's evidence (docs/DATABASE.md §19 describes the
 * concept — "concrete date-based holidays", per Phase 6's decision — but not
 * the exact column names). Mirrors the same interface-plus-placeholder
 * pattern already established for ApproverResolver/NullApproverResolver in
 * Phase 4/5.
 */
interface HolidayLookup
{
    public function isHoliday(int $companyId, Carbon $date): bool;
}
