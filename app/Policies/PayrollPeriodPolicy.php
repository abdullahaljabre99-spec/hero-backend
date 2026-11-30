<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Policies\Concerns\EnforcesPayrollScope;
use App\Application\Services\Reporting\ReportAccess;
use Illuminate\Support\Facades\DB;

class PayrollPeriodPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, ?Company $company = null): bool
    {
        $companyId = $this->payrollCompanyId($user, $company);

        return $this->canManagePayroll($user, $companyId, 'payroll.view')
            || $this->canManagePayroll($user, $companyId, 'payroll.periods.manage');
    }

    public function view(User $user, PayrollPeriod $period): bool
    {
        return $this->canManagePayroll($user, $period->company_id, 'payroll.view')
            || $this->canManagePayroll($user, $period->company_id, 'payroll.periods.manage');
    }

    public function create(User $user, Company $company): bool
    {
        return $this->canManagePayroll($user, $company->id, 'payroll.periods.manage');
    }

    public function delete(User $user, PayrollPeriod $period): bool
    {
        return $period->status === PayrollPeriodStatus::Open
            && ! $period->employeeRecords()->exists()
            && $this->canManagePayroll($user, $period->company_id, 'payroll.periods.manage');
    }

    public function calculate(User $user, PayrollPeriod $period): bool
    {
        if (! $this->canManagePayroll($user, $period->company_id, 'payroll.periods.manage')) {
            return false;
        }

        $eligibleEmployeeIds = DB::table('employees')
            ->where('company_id', $period->company_id)
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhereNotIn('status', ['terminated', 'resigned', 'suspended', 'inactive']);
            })
            ->select('id as employee_id');

        return app(ReportAccess::class)->scopeCoversEmployeeIds(
            $user,
            $period->company_id,
            'payroll.periods.manage',
            $eligibleEmployeeIds,
            'employee_id',
        );
    }

    public function submit(User $user, PayrollPeriod $period): bool
    {
        return $this->canManageWholePeriod($user, $period, 'payroll.periods.manage');
    }

    public function approve(User $user, PayrollPeriod $period): bool
    {
        return $this->canManageWholePeriod($user, $period, 'payroll.periods.approve');
    }

    public function close(User $user, PayrollPeriod $period): bool
    {
        return $this->canManageWholePeriod($user, $period, 'payroll.periods.close');
    }

    public function reopen(User $user, PayrollPeriod $period): bool
    {
        // No approved requirement in this execution authorizes reopening.
        // Post-closure corrections must use the retroactive adjustment flow.
        return false;
    }

    private function canManageWholePeriod(User $user, PayrollPeriod $period, string $permission): bool
    {
        if (! $this->canManagePayroll($user, $period->company_id, $permission)) {
            return false;
        }

        $recordEmployeeIds = DB::table('payroll_employee_records')
            ->where('company_id', $period->company_id)
            ->where('payroll_period_id', $period->id)
            ->select('employee_id');

        return app(ReportAccess::class)->scopeCoversEmployeeIds(
            $user,
            $period->company_id,
            $permission,
            $recordEmployeeIds,
            'employee_id',
        );
    }
}
