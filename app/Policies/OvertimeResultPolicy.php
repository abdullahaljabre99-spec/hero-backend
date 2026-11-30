<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Policies\Concerns\EnforcesOperationPermissions;

class OvertimeResultPolicy
{
    use EnforcesOperationPermissions;

    public function viewAny(User $user): bool
    {
        $companyId = $this->routeCompanyId();

        return $companyId !== null
            && $this->canOperate($user, 'overtime.results.view', $companyId)
            && app(ReportAccess::class)->hasScope($user, $companyId, 'overtime.results.view');
    }

    public function view(User $user, ?OvertimeResult $result = null): bool
    {
        return $result !== null
            && $this->canAccessEmployee($user, (int) $result->company_id, 'overtime.results.view', (int) $result->employee_id);
    }

    public function calculate(User $user, OvertimeAssignment $assignment): bool
    {
        return $this->canAccessEmployee(
            $user,
            (int) $assignment->company_id,
            'overtime.results.calculate',
            (int) $assignment->employee_id,
        );
    }

    public function approveHours(User $user, OvertimeResult $result): bool
    {
        return $this->canAccessEmployee(
            $user,
            (int) $result->company_id,
            'overtime.results.approve_hours',
            (int) $result->employee_id,
        )
            && ! $this->isOwnEmployeeRecord($user, $result->employee_id);
    }

    public function rejectHours(User $user, OvertimeResult $result): bool
    {
        return $this->canAccessEmployee(
            $user,
            (int) $result->company_id,
            'overtime.results.reject_hours',
            (int) $result->employee_id,
        )
            && ! $this->isOwnEmployeeRecord($user, $result->employee_id);
    }

    private function canAccessEmployee(User $user, int $companyId, string $permission, int $employeeId): bool
    {
        return $this->canOperate($user, $permission, $companyId)
            && app(ReportAccess::class)->canSeeEmployeeWithinGrantedPermissions(
                $user,
                $companyId,
                [$permission],
                $employeeId,
            );
    }
}
