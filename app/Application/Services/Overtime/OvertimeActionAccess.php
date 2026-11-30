<?php

namespace App\Application\Services\Overtime;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

class OvertimeActionAccess
{
    public function __construct(private readonly ReportAccess $reportAccess) {}

    public function authorizeEmployee(
        User $actor,
        int $companyId,
        int $employeeId,
        string $permission,
        bool $excludeOwnEmployee = false,
    ): void {
        $actor = User::query()->lockForUpdate()->find($actor->id);

        if ($actor === null
            || $actor->status !== 'active'
            || $actor->company_id === null
            || (int) $actor->company_id !== $companyId) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $employee = Employee::query()
            ->where('company_id', $companyId)
            ->whereKey($employeeId)
            ->lockForUpdate()
            ->first(['id']);

        if ($employee === null
            || ! $this->reportAccess->canSeeEmployeeWithinGrantedPermissions(
                $actor,
                $companyId,
                [$permission],
                $employeeId,
            )
            || ($excludeOwnEmployee && (int) $actor->employee_id === $employeeId)) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }
    }
}
