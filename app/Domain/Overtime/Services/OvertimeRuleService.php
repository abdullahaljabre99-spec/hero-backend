<?php

namespace App\Domain\Overtime\Services;

use App\Domain\Overtime\Models\OvertimeRule;

/**
 * docs/CLAUDE.md §55 "Business Rules vs Configuration": overtime rules
 * must be company-configurable, never hard-coded PHP conditions. This
 * service is the single place that resolves "the" rule for a company,
 * creating a sensible documented-default row on first use rather than
 * requiring every company to be seeded manually before Overtime can
 * function at all.
 */
class OvertimeRuleService
{
    public function forCompany(int $companyId): OvertimeRule
    {
        $rule = OvertimeRule::forCompany($companyId)->first();

        if ($rule !== null) {
            return $rule;
        }

        // ->fresh() re-selects so migration column defaults (minimum/
        // maximum minutes, rounding, etc.) are actually hydrated, rather
        // than reading as null on the very first use for a new company
        // (see docs/DECISIONS.md ADR-24 addendum / PayrollSettingService
        // for the identical fix applied in Phase 9).
        return OvertimeRule::create(['company_id' => $companyId])->fresh();
    }
}
