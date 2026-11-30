<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;

/**
 * Handling of HR service requests (company-level work queue). Review, decision
 * and completion are separate permissions (Save != Submit != Approve != Execute)
 * and nobody handles their own request (docs/MODULES.md §30, ADR-35 baseline).
 */
class ServiceRequestPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, Company $company): bool
    {
        return $this->holdsAny($user, $company->id);
    }

    public function view(User $user, ServiceRequest $request): bool
    {
        return $this->holdsAny($user, $request->company_id);
    }

    public function review(User $user, ServiceRequest $request): bool
    {
        return $this->canManagePayroll($user, $request->company_id, 'hr_services.requests.review')
            && ! $this->isRequester($user, $request);
    }

    public function decide(User $user, ServiceRequest $request): bool
    {
        return $this->canManagePayroll($user, $request->company_id, 'hr_services.requests.decide')
            && ! $this->isRequester($user, $request);
    }

    public function complete(User $user, ServiceRequest $request): bool
    {
        return $this->canManagePayroll($user, $request->company_id, 'hr_services.requests.complete')
            && ! $this->isRequester($user, $request);
    }

    public function cancel(User $user, ServiceRequest $request): bool
    {
        return ($this->isRequester($user, $request) && $request->status->isCancellableByRequester())
            || $this->canManagePayroll($user, $request->company_id, 'workflow.instances.cancel');
    }

    private function holdsAny(User $user, ?int $companyId): bool
    {
        foreach (['view', 'review', 'decide', 'complete'] as $ability) {
            if ($this->canManagePayroll($user, $companyId, 'hr_services.requests.'.$ability)) {
                return true;
            }
        }

        return false;
    }

    private function isRequester(User $user, ServiceRequest $request): bool
    {
        return $user->employee_id !== null && (int) $user->employee_id === (int) $request->employee_id;
    }
}
