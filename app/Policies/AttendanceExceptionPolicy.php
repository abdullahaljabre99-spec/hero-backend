<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesAttendanceScope;

class AttendanceExceptionPolicy
{
    use EnforcesAttendanceScope;

    public function viewAny(User $user): bool
    {
        return $this->canInRequestCompany($user, ['attendance.view']);
    }

    public function update(User $user, AttendanceException $exception): bool
    {
        return app(ReportAccess::class)->canSeeEmployee(
            $user,
            (int) $exception->company_id,
            'attendance.exceptions.resolve',
            (int) $exception->employee_id,
        );
    }
}
