<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Payroll\Models\PayrollSetting;

/** Mirrors App\Domain\Overtime\Services\OvertimeRuleService exactly. */
class PayrollSettingService
{
    public function forCompany(int $companyId): PayrollSetting
    {
        $setting = PayrollSetting::forCompany($companyId)->first();

        if ($setting !== null) {
            return $setting;
        }

        // create() returns an in-memory instance that only carries the
        // attributes explicitly passed to it — none of the migration's
        // DB-level column defaults (standard_month_days, the block_on_*
        // flags, etc.) are hydrated onto that instance without a
        // round-trip. ->fresh() re-selects the row so every default is
        // actually present before the caller uses it — otherwise the
        // very first calculation/approval for a brand-new company would
        // silently read every threshold/flag as null (docs/CLAUDE.md §56
        // "never fake functionality" cuts both ways: a silently-empty
        // default is as wrong as a fabricated one).
        return PayrollSetting::create(['company_id' => $companyId])->fresh();
    }
}
