<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Policies\Concerns\EnforcesPayrollScope;

class PayrollEmployeeRecordPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, ?Company $company = null): bool
    {
        $companyId = $this->payrollCompanyId($user, $company);

        return $this->canManagePayroll($user, $companyId, 'payroll.view');
    }

    public function view(User $user, PayrollEmployeeRecord $record): bool
    {
        return $this->canManagePayrollEmployee(
            $user,
            $record->company_id,
            'payroll.view',
            $record->employee_id,
        );
    }
}
