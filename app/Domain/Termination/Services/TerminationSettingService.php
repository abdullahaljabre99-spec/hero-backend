<?php

namespace App\Domain\Termination\Services;

use App\Domain\Termination\Models\TerminationSetting;

/** Mirrors PayrollSettingService: the row is created on first read, then re-read so DB defaults are hydrated. */
class TerminationSettingService
{
    public function forCompany(int $companyId): TerminationSetting
    {
        $setting = TerminationSetting::withoutGlobalScopes()->where('company_id', $companyId)->first();

        return $setting ?? TerminationSetting::withoutGlobalScopes()->create(['company_id' => $companyId])->fresh();
    }
}
