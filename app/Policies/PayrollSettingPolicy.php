<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;

class PayrollSettingPolicy
{
    use EnforcesPayrollScope;

    public function view(User $user, ?Company $company = null): bool
    {
        $companyId = $this->payrollCompanyId($user, $company);

        return $this->canManagePayroll($user, $companyId, 'payroll.view')
            || $this->canManagePayroll($user, $companyId, 'payroll.periods.manage');
    }

    public function update(User $user, ?Company $company = null): bool
    {
        return $this->canManagePayroll($user, $this->payrollCompanyId($user, $company), 'payroll.periods.manage');
    }
}
