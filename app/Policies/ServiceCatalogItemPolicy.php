<?php

namespace App\Policies;

use App\Domain\Company\Models\Company;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesPayrollScope;

/**
 * HR service catalog administration (company-level). Employees browse the
 * catalog through self-service, which never goes through this policy.
 */
class ServiceCatalogItemPolicy
{
    use EnforcesPayrollScope;

    public function viewAny(User $user, Company $company): bool
    {
        return $this->canManagePayroll($user, $company->id, 'hr_services.catalog.manage')
            || $this->canManagePayroll($user, $company->id, 'hr_services.requests.view');
    }

    public function view(User $user, ServiceCatalogItem $item): bool
    {
        return $this->canManagePayroll($user, $item->company_id, 'hr_services.catalog.manage')
            || $this->canManagePayroll($user, $item->company_id, 'hr_services.requests.view');
    }

    public function create(User $user, Company $company): bool
    {
        return $this->canManagePayroll($user, $company->id, 'hr_services.catalog.manage');
    }

    public function update(User $user, ServiceCatalogItem $item): bool
    {
        return $this->canManagePayroll($user, $item->company_id, 'hr_services.catalog.manage');
    }
}
