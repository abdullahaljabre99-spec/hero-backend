<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollManualAdjustment;
use App\Policies\Concerns\EnforcesPayrollScope;

/**
 * docs/DATABASE.md §28: "Manual adjustment permission is independent" —
 * distinct from ordinary period management.
 */
class PayrollManualAdjustmentPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, ?Company $company = null): bool
    {
        $companyId = $this->payrollCompanyId($user, $company);

        return $this->canManagePayroll($user, $companyId, 'payroll.view');
    }

    public function view(User $user, PayrollManualAdjustment $adjustment): bool
    {
        $employeeId = $adjustment->employeeRecord()->value('employee_id');

        return $this->canManagePayrollEmployee(
            $user,
            $adjustment->company_id,
            'payroll.view',
            $employeeId === null ? null : (int) $employeeId,
        );
    }

    public function create(User $user, ?Company $company = null): bool
    {
        return $this->canManagePayroll($user, $this->payrollCompanyId($user, $company), 'payroll.manual_adjustments.manage');
    }
}
