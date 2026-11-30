<?php

namespace App\Domain\Lifecycle\Services;

use App\Domain\Lifecycle\Models\LifecycleSetting;

/** Mirrors PayrollSettingService / OvertimeRuleService exactly (create + ->fresh() to hydrate DB defaults). */
class LifecycleSettingService
{
    public function forCompany(int $companyId): LifecycleSetting
    {
        $setting = LifecycleSetting::forCompany($companyId)->first();

        if ($setting !== null) {
            return $setting;
        }

        return LifecycleSetting::create(['company_id' => $companyId])->fresh();
    }

    /**
     * Resolves the "expiring soon" window. An explicit override wins;
     * otherwise the company-configured warning days; null means no window is
     * configured, so nothing is reported (no warning period is invented).
     */
    public function warningWindow(int $companyId, string $settingColumn, ?int $override = null): ?int
    {
        if ($override !== null) {
            return $override;
        }

        $value = $this->forCompany($companyId)->{$settingColumn};

        return $value === null ? null : (int) $value;
    }
}
