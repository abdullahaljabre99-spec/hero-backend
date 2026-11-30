<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\ExchangeRate;
use App\Policies\Concerns\EnforcesPayrollScope;

class ExchangeRatePolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, ?Company $company = null): bool
    {
        if ($company === null) {
            return false;
        }

        return $this->canManagePayroll($user, $company->id, 'payroll.exchange_rates.manage')
            || $this->canManagePayroll($user, $company->id, 'payroll.view');
    }

    public function view(User $user, ExchangeRate $rate): bool
    {
        return $this->canManagePayroll($user, $rate->company_id, 'payroll.view')
            || $this->canManagePayroll($user, $rate->company_id, 'payroll.exchange_rates.manage');
    }

    public function create(User $user, ?Company $company = null): bool
    {
        return $company !== null
            && $this->canManagePayroll($user, $company->id, 'payroll.exchange_rates.manage');
    }
}
