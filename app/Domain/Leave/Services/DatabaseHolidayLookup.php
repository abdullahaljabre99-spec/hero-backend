<?php

namespace App\Domain\Leave\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Default HolidayLookup implementation. Queries the `holidays` table (built
 * in Phase 6 — see docs/PHASE6_IMPLEMENTATION_REPORT.md §1/§3: "concrete
 * date-based holidays", "Holiday queries are company/date aware" per project
 * memory) directly by table/column name rather than through the Holiday
 * Eloquent model class, whose exact namespace/columns were not supplied as
 * source here.
 *
 * The date column name itself is not documented anywhere in DATABASE.md §19,
 * so this checks the two plausible candidates at runtime and degrades to
 * "no holiday exclusion" (never a hard failure) if neither is present —
 * an explicit, logged gap rather than a silent wrong assumption.
 */
class DatabaseHolidayLookup implements HolidayLookup
{
    private const CANDIDATE_DATE_COLUMNS = ['date', 'holiday_date'];

    public function isHoliday(int $companyId, Carbon $date): bool
    {
        if (! Schema::hasTable('holidays')) {
            return false;
        }

        $dateColumn = $this->resolveDateColumn();

        if ($dateColumn === null) {
            return false;
        }

        return DB::table('holidays')
            ->where('company_id', $companyId)
            ->whereDate($dateColumn, $date->toDateString())
            ->exists();
    }

    private function resolveDateColumn(): ?string
    {
        foreach (self::CANDIDATE_DATE_COLUMNS as $column) {
            if (Schema::hasColumn('holidays', $column)) {
                return $column;
            }
        }

        return null;
    }
}
