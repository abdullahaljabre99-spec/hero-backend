<?php

namespace App\Policies;

use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesAttendanceScope;

class AttendanceDailyResultPolicy
{
    use EnforcesAttendanceScope;

    public function viewAny(User $user): bool
    {
        return $this->canInRequestCompany($user, ['attendance.view']);
    }

    /** "create" = recalculate daily results (writes derived attendance data). */
    public function create(User $user): bool
    {
        return $this->canInRequestCompany($user, ['attendance.results.calculate']);
    }
}
