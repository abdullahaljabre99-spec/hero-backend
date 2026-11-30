<?php

namespace App\Policies;

use App\Application\Services\Leave\LeaveScopeResolver;
use App\Domain\Identity\Models\User;

/** Viewing balances and adjusting them are different permissions; adjusting never follows from viewing. */
class LeaveBalanceAccountPolicy
{
    public function viewAny(User $user): bool
    {
        $companyId = $this->companyId();

        return $companyId !== null
            && (app(LeaveScopeResolver::class)->hasAccess($user, $companyId, 'leave.balances.view')
                || app(LeaveScopeResolver::class)->hasAccess($user, $companyId, 'leave.balances.adjust'));
    }

    public function view(User $user, mixed $account = null): bool
    {
        $companyId = (int) ($account?->company_id ?? 0);

        return $companyId > 0
            && app(LeaveScopeResolver::class)->allowsEmployeeWithAnyPermission(
                $user,
                $companyId,
                ['leave.balances.view', 'leave.balances.adjust'],
                (int) $account->employee_id,
            );
    }

    public function create(User $user): bool
    {
        return false;
    }

    /** Manual balance adjustment (route has no record; company comes from the route). */
    public function update(User $user, mixed $account = null): bool
    {
        return app(LeaveScopeResolver::class)->hasAccess($user, $this->companyId(), 'leave.balances.adjust');
    }

    public function delete(User $user, mixed $account = null): bool
    {
        return false;
    }

    private function companyId(): ?int
    {
        $company = request()->route()?->parameter('company');

        return $company instanceof \App\Domain\Company\Models\Company
            ? (int) $company->id
            : (is_numeric($company) ? (int) $company : null);
    }
}
