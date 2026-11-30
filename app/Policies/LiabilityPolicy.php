<?php

namespace App\Policies;

use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;

class LiabilityPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user): bool
    {
        return $this->canManagePayroll($user, $user->company_id, 'financial_requests.view');
    }

    public function view(User $user, Liability $liability): bool
    {
        return $this->canManagePayroll($user, $liability->company_id, 'financial_requests.view');
    }
}
