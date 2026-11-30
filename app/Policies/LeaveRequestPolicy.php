<?php

namespace App\Policies;

use App\Application\Services\Leave\LeaveScopeResolver;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveRequest;

/**
 * Approval authority is further restricted to the currently resolved workflow approver.
 */
class LeaveRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return app(LeaveScopeResolver::class)->hasAccess($user, $this->companyId(), 'leave.requests.view');
    }

    public function view(User $user, ?LeaveRequest $request = null): bool
    {
        if ($request === null) {
            return $this->viewAny($user);
        }

        return app(LeaveScopeResolver::class)->allowsEmployee(
            $user,
            (int) $request->company_id,
            'leave.requests.view',
            (int) $request->employee_id,
        );
    }

    public function create(User $user): bool
    {
        return app(LeaveScopeResolver::class)->hasAccess($user, $this->companyId(), 'leave.requests.create');
    }

    public function approve(User $user, LeaveRequest $request): bool
    {
        return $this->canActOn($user, $request, 'leave.requests.approve');
    }

    public function reject(User $user, LeaveRequest $request): bool
    {
        return $this->canActOn($user, $request, 'leave.requests.reject');
    }

    public function return(User $user, LeaveRequest $request): bool
    {
        return $this->canActOn($user, $request, 'leave.requests.return');
    }

    public function cancel(User $user, LeaveRequest $request): bool
    {
        return app(LeaveScopeResolver::class)->allowsEmployee(
                $user,
                (int) $request->company_id,
                'leave.requests.cancel',
                (int) $request->employee_id,
            )
            || $this->isOwnRequest($user, $request);
    }

    public function resubmit(User $user, LeaveRequest $request): bool
    {
        return $this->canActOn($user, $request, 'leave.requests.resubmit')
            || $this->isOwnRequest($user, $request);
    }

    private function canActOn(User $user, LeaveRequest $request, string $permission): bool
    {
        return (int) $user->employee_id !== (int) $request->employee_id
            && app(LeaveScopeResolver::class)->allowsEmployee(
                $user,
                (int) $request->company_id,
                $permission,
                (int) $request->employee_id,
            );
    }

    private function companyId(): ?int
    {
        $company = request()->route()?->parameter('company');

        return $company instanceof \App\Domain\Company\Models\Company
            ? (int) $company->id
            : (is_numeric($company) ? (int) $company : null);
    }

    private function isOwnRequest(User $user, LeaveRequest $request): bool
    {
        return $user->employee_id !== null
            && (int) $user->employee_id === (int) $request->employee_id;
    }
}
