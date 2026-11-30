<?php

namespace App\Policies;

use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;

class RepaymentPlanPolicy
{
    use EnforcesPayrollScope;

    public function view(User $user, RepaymentPlan $plan): bool
    {
        return $this->canManagePayroll($user, $plan->company_id, 'financial_requests.view');
    }

    public function adjust(User $user, RepaymentPlan $plan): bool
    {
        return $this->canManagePayroll($user, $plan->company_id, 'repayment_plans.adjust');
    }
}
