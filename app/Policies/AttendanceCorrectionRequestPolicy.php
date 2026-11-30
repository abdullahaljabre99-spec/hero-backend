<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesAttendanceScope;

/**
 * Separate abilities for submitting on someone's behalf, deciding, and applying (docs/WORKFLOWS.md
 * §10: correction approval and application are distinct, and corrections change attendance). The
 * employee a correction concerns can never approve/apply it.
 */
class AttendanceCorrectionRequestPolicy
{
    use EnforcesAttendanceScope;

    public function viewAny(User $user): bool
    {
        return $this->canInRequestCompany($user, ['attendance.view', 'attendance.corrections.manage']);
    }

    public function create(User $user): bool
    {
        return $this->canInRequestCompany($user, ['attendance.corrections.manage']);
    }

    public function createForEmployee(User $user, Company $company, Employee $employee): bool
    {
        return (int) $employee->company_id === (int) $company->id
            && $this->canSeeCorrectionEmployee(
                $user,
                (int) $company->id,
                (int) $employee->id,
                'attendance.corrections.manage',
            );
    }

    public function approve(User $user, $correction): bool
    {
        return $this->canManageCorrectionEmployee(
            $user,
            (int) $correction->company_id,
            (int) $correction->employee_id,
            'attendance.corrections.approve',
        )
            && ! $this->isOwn($user, $correction);
    }

    public function reject(User $user, $correction): bool
    {
        return $this->approve($user, $correction);
    }

    public function apply(User $user, $correction): bool
    {
        return $this->canManageCorrectionEmployee(
            $user,
            (int) $correction->company_id,
            (int) $correction->employee_id,
            'attendance.corrections.apply',
        )
            && ! $this->isOwn($user, $correction);
    }

    private function canSeeCorrectionEmployee(
        User $user,
        int $companyId,
        int $employeeId,
        string $permission,
    ): bool {
        return app(ReportAccess::class)->canSeeEmployee(
            $user,
            $companyId,
            $permission,
            $employeeId,
        );
    }

    private function canManageCorrectionEmployee(
        User $user,
        int $companyId,
        int $employeeId,
        string $permission,
    ): bool {
        return (int) $user->company_id === $companyId
            && $this->canSeeCorrectionEmployee($user, $companyId, $employeeId, $permission);
    }

    private function isOwn(User $user, $correction): bool
    {
        return $user->employee_id !== null && (int) $user->employee_id === (int) $correction->employee_id;
    }
}
