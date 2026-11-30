<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Shift\Models\Shift;
use App\Policies\Concerns\EnforcesAttendanceScope;

class ShiftPolicy
{
    use EnforcesAttendanceScope;

    /**
     * View the list of shifts in the authorized company.
     */
    public function viewAny(User $user): bool
    {
        return $this->canInRequestCompany(
            $user,
            ['shifts.view', 'shifts.manage']
        );
    }

    /**
     * View a specific shift in the authorized company.
     */
    public function view(User $user, Shift $shift): bool
    {
        return $this->canInCompany(
            $user,
            $shift->company_id,
            ['shifts.view', 'shifts.manage']
        );
    }

    /**
     * Create shifts in the authorized company.
     */
    public function create(User $user): bool
    {
        return $this->canInRequestCompany(
            $user,
            ['shifts.manage']
        );
    }

    /**
     * Update a shift in the authorized company.
     */
    public function update(User $user, Shift $shift): bool
    {
        return $this->canInCompany(
            $user,
            $shift->company_id,
            ['shifts.manage']
        );
    }

    /**
     * Delete a shift in the authorized company.
     */
    public function delete(User $user, Shift $shift): bool
    {
        return $this->canInCompany(
            $user,
            $shift->company_id,
            ['shifts.manage']
        );
    }
}
