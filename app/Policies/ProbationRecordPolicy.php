<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\ProbationRecord;
use Illuminate\Database\Eloquent\Model;

class ProbationRecordPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'probation';
    }

    public function decide(User $user, ProbationRecord $record): bool
    {
        return $this->isCurrentCompany($record->company_id)
            && $this->canManagePayrollEmployee($user, $record->company_id, 'probation.decide', $record->employee_id)
            && ! $this->isSelfActor($user, $record->employee_id);
    }

    public function view(User $user, Model $record): bool
    {
        return $record instanceof ProbationRecord
            && $this->isCurrentCompany((int) $record->company_id)
            && app(ReportAccess::class)->canSeeEmployeeWithinAnyGrantedPermission(
                $user,
                (int) $record->company_id,
                ['probation.view', 'probation.manage'],
                (int) $record->employee_id,
            );
    }

    public function start(User $user, Company $company, Employee $employee): bool
    {
        return $this->isCurrentCompany($company->id)
            && (int) $employee->company_id === $company->id
            && $this->canManagePayrollEmployee($user, $company->id, 'probation.manage', $employee->id);
    }

    private function isCurrentCompany(int $companyId): bool
    {
        return app()->bound(CompanyContext::class)
            && app(CompanyContext::class)->companyId() === $companyId;
    }
}
