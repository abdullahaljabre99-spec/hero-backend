<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Policies\Concerns\EnforcesPayrollScope;

/**
 * Phase 10 (ADR-29): retroactive payroll is financially sensitive. Reuses
 * the existing granular Payroll authorization (EnforcesPayrollScope /
 * User::hasPermission) — a dedicated permission key, never
 * "authenticated is enough", and same-company only.
 */
class RetroactiveAdjustmentPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, ?Company $company = null): bool
    {
        $companyId = $this->payrollCompanyId($user, $company);

        return $this->canManagePayroll($user, $companyId, 'payroll.view');
    }

    public function view(User $user, RetroactiveAdjustment $adjustment): bool
    {
        return $this->canManagePayrollEmployee(
            $user,
            $adjustment->company_id,
            'payroll.view',
            $adjustment->employee_id,
        );
    }

    public function create(User $user, ?Company $company = null): bool
    {
        return $this->canManagePayroll($user, $this->payrollCompanyId($user, $company), 'payroll.retroactive_adjustments.manage');
    }

    public function update(User $user, RetroactiveAdjustment $adjustment): bool
    {
        return $this->canManagePayrollEmployee(
            $user,
            $adjustment->company_id,
            'payroll.retroactive_adjustments.manage',
            $adjustment->employee_id,
        );
    }
}
