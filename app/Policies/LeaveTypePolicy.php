<?php

namespace App\Policies;

use App\Application\Services\Leave\LeaveScopeResolver;
use App\Domain\Identity\Models\User;

class LeaveTypePolicy
{
    public function viewAny(User $user): bool
    {
        $companyId = $this->companyId();

        return $companyId !== null
            && app(LeaveScopeResolver::class)->hasCompanyWideAccessForAnyPermission(
                $user,
                $companyId,
                ['leave.types.view', 'leave.types.manage'],
            );
    }

    public function view(User $user, mixed $leaveType = null): bool
    {
        $companyId = $leaveType?->company_id ?? $this->companyId();

        return $companyId !== null
            && app(LeaveScopeResolver::class)->hasCompanyWideAccessForAnyPermission(
                $user,
                (int) $companyId,
                ['leave.types.view', 'leave.types.manage'],
            );
    }

    public function create(User $user): bool
    {
        return app(LeaveScopeResolver::class)->hasCompanyWideAccess($user, $this->companyId(), 'leave.types.manage');
    }

    public function update(User $user, mixed $leaveType = null): bool
    {
        $companyId = $leaveType?->company_id ?? $this->companyId();

        return $companyId !== null
            && app(LeaveScopeResolver::class)->hasCompanyWideAccess($user, (int) $companyId, 'leave.types.manage');
    }

    public function delete(User $user, mixed $leaveType = null): bool
    {
        return $this->update($user, $leaveType);
    }

    private function companyId(): ?int
    {
        $company = request()->route()?->parameter('company');

        return $company instanceof \App\Domain\Company\Models\Company
            ? (int) $company->id
            : (is_numeric($company) ? (int) $company : null);
    }
}
