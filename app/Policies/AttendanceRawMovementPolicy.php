<?php

namespace App\Policies;

use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Identity\Models\User;

/**
 * Raw movements are the immutable evidence behind attendance. Reading them needs `attendance.view`;
 * entering one by hand (which is how a fake punch would be created) needs the separate, more sensitive
 * `attendance.movements.create`. Company membership alone grants neither.
 */
class AttendanceRawMovementPolicy
{
    public function viewAny(User $user): bool
    {
        $companyId = $this->requestCompanyId();
        if ($companyId === null) {
            return false;
        }

        return app(AttendanceBranchScopeResolver::class)
            ->resolve($user, $companyId, ['attendance.view']) !== null;
    }

    public function view(User $user, AttendanceRawMovement $movement): bool
    {
        $scope = app(AttendanceBranchScopeResolver::class)->resolve($user, (int) $movement->company_id, ['attendance.view']);

        return $scope !== null
            && $scope->allowsBranch($movement->branch_id !== null ? (int) $movement->branch_id : null);
    }

    public function create(User $user): bool
    {
        $companyId = $this->requestCompanyId();
        if ($companyId === null) {
            return false;
        }

        return app(AttendanceBranchScopeResolver::class)
            ->resolve($user, $companyId, ['attendance.movements.create']) !== null;
    }

    private function requestCompanyId(): ?int
    {
        if (! app()->bound(CompanyContext::class)) {
            return null;
        }

        return app(CompanyContext::class)->companyId();
    }
}
