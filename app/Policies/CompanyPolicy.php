<?php

namespace App\Policies;

use App\Application\Services\Tenancy\CompanyAccessGuard;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesCompanyPermission;

/**
 * Listing stays open to authenticated users (the list itself is narrowed to the caller's
 * company in CompanyController). Reading one specific company requires membership of it or explicit
 * platform-level authorization. Updating requires `company.manage` (status: platform only).
 * Creating a company is denied over HTTP (see create()); provisioning is a platform console flow.
 */
class CompanyPolicy
{
    use EnforcesCompanyPermission;

    public function __construct(private readonly CompanyAccessGuard $guard) {}

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Company $company): bool
    {
        return $this->guard->allows($user, $company->id);
    }

    /**
     * Fail closed. No documented permission covers creating a company (`platform.identity.manage`
     * is Identity & Access administration, not tenant provisioning), so the API refuses it for
     * everyone until the authorization for tenant provisioning is decided. Companies can still be
     * provisioned through CreateCompanyAction (seeders / console), which is not an HTTP surface.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Changing the company profile (name, code) needs the explicit `company.manage` permission inside
     * the company (or platform authorization). Membership alone is not enough.
     */
    public function update(User $user, Company $company): bool
    {
        return $this->allowedFor($user, $company->id, 'company.manage', allowPlatform: true);
    }

    /**
     * Activating/deactivating a whole tenant is a platform operation, never a company-admin one.
     */
    public function updateStatus(User $user, Company $company): bool
    {
        return $this->guard->isPlatformUser($user);
    }

    /** Provisioning a tenant and its first administrator: platform permission, never a company one. */
    public function provision(User $user): bool
    {
        return $user->hasPermission('platform.companies.provision');
    }

    public function delete(User $user, Company $company): bool
    {
        return $this->guard->isPlatformUser($user);
    }
}
