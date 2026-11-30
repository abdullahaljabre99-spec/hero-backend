<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\TransferRequest;

class TransferRequestPolicy extends LifecyclePolicy
{
    protected function prefix(): string
    {
        return 'transfers';
    }

    public function approve(User $user, TransferRequest $record): bool
    {
        return $this->canManagePayrollEmployee($user, $record->company_id, 'transfers.approve', $record->employee_id)
            && ! $this->isSubject($user, $record)
            && ! $this->isRequester($user, $record);
    }

    public function execute(User $user, TransferRequest $record): bool
    {
        return $this->canManagePayrollEmployee($user, $record->company_id, 'transfers.execute', $record->employee_id)
            && ! $this->isSubject($user, $record);
    }

    /** The employee affected by the operation may never approve or execute it (self-approval baseline). */
    private function isSubject(User $user, TransferRequest $record): bool
    {
        return $this->isSelfActor($user, $record->employee_id);
    }

    private function isRequester(User $user, TransferRequest $record): bool
    {
        return $record->created_by_user_id !== null
            && (int) $record->created_by_user_id === (int) $user->id;
    }
}
