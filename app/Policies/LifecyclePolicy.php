<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared authorization for the Phase 12 lifecycle resources. Every ability
 * is a company-scoped permission check (platform admin bypass follows the
 * existing EnforcesPayrollScope rule); a different company's user is always
 * refused. Approve/execute refuse the subject employee, and approval also
 * refuses the request creator.
 * Subclasses only declare the permission prefix.
 */
abstract class LifecyclePolicy
{
    use EnforcesPayrollScope;

    abstract protected function prefix(): string;

    /**
     * Collection abilities are authorized against the ROUTE company (passed
     * explicitly), never the user's own company_id, so a member of company B
     * cannot list or create in company A (tenant isolation).
     */
    public function viewAny(User $user, Company $company): bool
    {
        return $this->allows($user, $company->id, 'view') || $this->allows($user, $company->id, 'manage');
    }

    public function view(User $user, Model $record): bool
    {
        return $this->canManagePayrollEmployee($user, $record->company_id, $this->prefix().'.view', $record->employee_id)
            || $this->canManagePayrollEmployee($user, $record->company_id, $this->prefix().'.manage', $record->employee_id);
    }

    public function create(User $user, Company $company): bool
    {
        return $this->allows($user, $company->id, 'manage');
    }

    public function update(User $user, Model $record): bool
    {
        return $this->canManagePayrollEmployee($user, $record->company_id, $this->prefix().'.manage', $record->employee_id);
    }

    protected function allows(User $user, ?int $companyId, string $ability): bool
    {
        return $this->canManagePayroll($user, $companyId, $this->prefix().'.'.$ability);
    }

    protected function isSelfActor(User $user, ?int $subjectEmployeeId): bool
    {
        return $user->employee_id !== null && $subjectEmployeeId !== null && (int) $user->employee_id === (int) $subjectEmployeeId;
    }
}
