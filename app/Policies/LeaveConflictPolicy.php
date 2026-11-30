<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesOperationPermissions;

class LeaveConflictPolicy
{
    use EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        return $this->canOperate($user, ['leave.conflicts.view', 'leave.conflicts.resolve']);
    }

    public function view(User $user, mixed $conflict = null): bool
    {
        return $this->canOperate($user, ['leave.conflicts.view', 'leave.conflicts.resolve'], $conflict?->company_id);
    }

    public function resolve(User $user, mixed $conflict = null): bool
    {
        return $this->canOperate($user, 'leave.conflicts.resolve', $conflict?->company_id);
    }
}
