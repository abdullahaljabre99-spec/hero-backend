<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesOperationPermissions;

class HolidayPolicy
{
    use EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        return $this->canOperate($user, ['holidays.view', 'holidays.manage']);
    }

    public function view(User $user, mixed $holiday = null): bool
    {
        return $this->canOperate($user, ['holidays.view', 'holidays.manage'], $holiday?->company_id);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user, 'holidays.manage');
    }

    public function update(User $user, mixed $holiday = null): bool
    {
        return $this->canOperate($user, 'holidays.manage', $holiday?->company_id);
    }

    public function delete(User $user, mixed $holiday = null): bool
    {
        return $this->canOperate($user, 'holidays.manage', $holiday?->company_id);
    }
}
