<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\Promotion;

class PromotionPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'promotions';
    }

    public function approve(User $user, Promotion $record): bool
    {
        return $this->canManagePayrollEmployee($user, $record->company_id, 'promotions.approve', $record->employee_id)
            && ! $this->isSubject($user, $record)
            && ! $this->isRequester($user, $record);
    }

    public function execute(User $user, Promotion $record): bool
    {
        return $this->canManagePayrollEmployee($user, $record->company_id, 'promotions.execute', $record->employee_id)
            && ! $this->isSubject($user, $record);
    }

    /** The employee affected by the operation may never approve or execute it (self-approval baseline). */
    private function isSubject(User $user, Promotion $record): bool
    {
        return $this->isSelfActor($user, $record->employee_id);
    }

    private function isRequester(User $user, Promotion $record): bool
    {
        return $record->created_by_user_id !== null
            && (int) $record->created_by_user_id === (int) $user->id;
    }
}
