<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Policies\Concerns\EnforcesOperationPermissions;

/**
 * Every lifecycle action has its own permission. Deciding (approve / reject / return) additionally
 * refuses when the assignment belongs to the actor's own employee record.
 */
class OvertimeAssignmentPolicy
{
    use EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        $companyId = $this->routeCompanyId();

        return $companyId !== null
            && $this->canOperate($user, 'overtime.assignments.view', $companyId)
            && app(ReportAccess::class)->hasScope($user, $companyId, 'overtime.assignments.view');
    }

    public function view(User $user, ?OvertimeAssignment $assignment = null): bool
    {
        return $assignment !== null
            && $this->canAccessEmployee($user, $assignment, 'overtime.assignments.view');
    }

    public function create(User $user): bool
    {
        $companyId = $this->routeCompanyId();

        return $companyId !== null
            && $this->canOperate($user, 'overtime.assignments.create', $companyId)
            && app(ReportAccess::class)->hasScope($user, $companyId, 'overtime.assignments.create');
    }

    public function submit(User $user, OvertimeAssignment $assignment): bool
    {
        return $this->canAccessEmployee($user, $assignment, 'overtime.assignments.submit');
    }

    public function approve(User $user, OvertimeAssignment $assignment): bool
    {
        return $this->canAccessEmployee($user, $assignment, 'overtime.assignments.approve')
            && ! $this->isOwnEmployeeRecord($user, $assignment->employee_id);
    }

    public function reject(User $user, OvertimeAssignment $assignment): bool
    {
        return $this->canAccessEmployee($user, $assignment, 'overtime.assignments.reject')
            && ! $this->isOwnEmployeeRecord($user, $assignment->employee_id);
    }

    public function return(User $user, OvertimeAssignment $assignment): bool
    {
        return $this->canAccessEmployee($user, $assignment, 'overtime.assignments.return')
            && ! $this->isOwnEmployeeRecord($user, $assignment->employee_id);
    }

    public function cancel(User $user, OvertimeAssignment $assignment): bool
    {
        return $this->canAccessEmployee($user, $assignment, 'overtime.assignments.cancel');
    }

    private function canAccessEmployee(User $user, OvertimeAssignment $assignment, string $permission): bool
    {
        return $this->canOperate($user, $permission, $assignment->company_id)
            && app(ReportAccess::class)->canSeeEmployeeWithinGrantedPermissions(
                $user,
                (int) $assignment->company_id,
                [$permission],
                (int) $assignment->employee_id,
            );
    }
}
