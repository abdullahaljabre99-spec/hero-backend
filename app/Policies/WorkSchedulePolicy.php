<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesAttendanceScope;

/** Shift/work-schedule definitions drive attendance calculation: managing them needs `shifts.manage`. */
class WorkSchedulePolicy
{
    use EnforcesAttendanceScope;

    public function viewAny(User $user): bool
    {
        return $this->canInRequestCompany($user, ['shifts.view', 'shifts.manage']);
    }

    public function view(User $user, $model): bool
    {
        return $this->canInCompany($user, $model->company_id, ['shifts.view', 'shifts.manage']);
    }

    public function create(User $user): bool
    {
        return $this->canInRequestCompany($user, ['shifts.manage']);
    }

    public function update(User $user, $model): bool
    {
        return $this->canInCompany($user, $model->company_id, ['shifts.manage']);
    }

    public function delete(User $user, $model): bool
    {
        return $this->canInCompany($user, $model->company_id, ['shifts.manage']);
    }
}
