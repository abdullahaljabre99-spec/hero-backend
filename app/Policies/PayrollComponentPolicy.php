<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Policies\Concerns\EnforcesPayrollScope;

class PayrollComponentPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, ?Company $company = null): bool
    {
        $companyId = $this->payrollCompanyId($user, $company);

        return $this->canManagePayroll($user, $companyId, 'payroll.view')
            || $this->canManagePayroll($user, $companyId, 'payroll.components.manage');
    }

    public function view(User $user, PayrollComponent $component): bool
    {
        return $this->canManagePayroll($user, $component->company_id, 'payroll.view')
            || $this->canManagePayroll($user, $component->company_id, 'payroll.components.manage');
    }

    public function create(User $user, ?Company $company = null): bool
    {
        return $this->canManagePayroll($user, $this->payrollCompanyId($user, $company), 'payroll.components.manage');
    }

    public function update(User $user, PayrollComponent $component): bool
    {
        return $this->canManagePayroll($user, $component->company_id, 'payroll.components.manage');
    }
}
