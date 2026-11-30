<?php

namespace App\Policies;

use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;

/**
 * docs/MODULES.md §30 self-approval baseline (same restriction Leave
 * applies, LeaveRequestPolicy precedent): a user may not review/approve/
 * disburse their own financial request.
 */
class FinancialRequestPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user): bool
    {
        return $this->canManagePayroll($user, $user->company_id, 'financial_requests.view')
            || $this->canManagePayroll($user, $user->company_id, 'financial_requests.manage');
    }

    public function view(User $user, FinancialRequest $request): bool
    {
        return $this->canManagePayrollEmployee(
            $user,
            $request->company_id,
            'financial_requests.view',
            $request->employee_id,
        ) || $this->canManagePayrollEmployee(
            $user,
            $request->company_id,
            'financial_requests.manage',
            $request->employee_id,
        );
    }

    public function create(User $user): bool
    {
        return $this->canManagePayroll($user, $user->company_id, 'financial_requests.manage');
    }

    public function createForEmployee(User $user, \App\Domain\Company\Models\Company $company, \App\Domain\Employee\Models\Employee $employee): bool
    {
        return (int) $employee->company_id === (int) $company->id
            && $this->canManagePayrollEmployee(
                $user,
                $company->id,
                'financial_requests.manage',
                $employee->id,
            );
    }

    public function submit(User $user, FinancialRequest $request): bool
    {
        return $this->canManagePayrollEmployee($user, $request->company_id, 'financial_requests.manage', $request->employee_id);
    }

    public function cancel(User $user, FinancialRequest $request): bool
    {
        return $this->canManagePayrollEmployee($user, $request->company_id, 'financial_requests.manage', $request->employee_id);
    }

    public function review(User $user, FinancialRequest $request): bool
    {
        return $this->canManagePayroll($user, $request->company_id, 'financial_requests.review')
            && ! $this->isSelfActor($user, $request);
    }

    public function decide(User $user, FinancialRequest $request): bool
    {
        return $this->canManagePayroll($user, $request->company_id, 'financial_requests.approve')
            && ! $this->isSelfActor($user, $request);
    }

    public function disburse(User $user, FinancialRequest $request): bool
    {
        return $this->canManagePayroll($user, $request->company_id, 'financial_requests.disburse')
            && ! $this->isSelfActor($user, $request);
    }

    private function isSelfActor(User $user, FinancialRequest $request): bool
    {
        return isset($user->employee_id) && $user->employee_id !== null && $user->employee_id === $request->employee_id;
    }
}
