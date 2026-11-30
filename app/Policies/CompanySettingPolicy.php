<?php

namespace App\Policies;

use App\Domain\Company\Models\CompanySetting;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesOperationPermissions;

/**
 * Company general settings (timezone, language, date format, default currency, fiscal-year start).
 * Reading and changing are separate permissions; being a member of the company grants neither.
 */
class CompanySettingPolicy
{
    use EnforcesOperationPermissions;

    public function view(User $user, ?CompanySetting $setting = null): bool
    {
        return $this->canOperate($user, ['company.settings.view', 'company.settings.manage'], $setting?->company_id);
    }

    public function update(User $user, ?CompanySetting $setting = null): bool
    {
        return $this->canOperate($user, 'company.settings.manage', $setting?->company_id);
    }
}
