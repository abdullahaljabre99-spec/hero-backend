<?php

namespace App\Policies;

use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;

class FinancialRequestTypePolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user): bool
    {
        return $this->canManagePayroll($user, $user->company_id, 'financial_requests.view')
            || $this->canManagePayroll($user, $user->company_id, 'financial_requests.manage')
            || $this->canManagePayroll($user, $user->company_id, 'financial_request_types.manage');
    }

    public function create(User $user): bool
    {
        return $this->canManagePayroll($user, $user->company_id, 'financial_request_types.manage');
    }

    public function update(User $user, FinancialRequestType $type): bool
    {
        return $this->canManagePayroll($user, $type->company_id, 'financial_request_types.manage');
    }
}
