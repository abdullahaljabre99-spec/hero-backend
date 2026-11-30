<?php

namespace App\Policies;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Reporting\Reports\ReportDefinition;

/**
 * Phase 15 abilities. Every ability is authorized against the ROUTE company
 * (passed explicitly) and requires the caller to belong to it; unlike some
 * earlier policies there is deliberately NO platform-admin bypass, because
 * reports never read across companies. Data scope is applied afterwards by
 * ReportAccess::scopeFor() in the query layer.
 */
class ReportingPolicy
{
    public function __construct(private readonly ReportAccess $access) {}

    public function viewAnyReport(User $user, Company $company): bool
    {
        return $this->access->hasScope($user, $company->id, 'reports.view');
    }

    public function viewReport(User $user, Company $company, ReportDefinition $report): bool
    {
        return $this->has($user, $company, array_merge(['reports.view'], $report->extraPermissions()));
    }

    /** Exporting needs the export grant on top of everything viewing the report needs. */
    public function exportReport(User $user, Company $company, ReportDefinition $report): bool
    {
        return $this->has($user, $company, array_merge(['reports.view', 'reports.export'], $report->extraPermissions()));
    }

    public function viewDashboard(User $user, Company $company): bool
    {
        return $this->access->hasScope($user, $company->id, 'dashboard.view');
    }

    public function viewAuditLogs(User $user, Company $company): bool
    {
        if (! $this->access->hasScope($user, $company->id, 'audit.view')) {
            return false;
        }

        return $this->access->scopeFor($user, $company->id, 'audit.view')->companyWide;
    }

    public function search(User $user, Company $company): bool
    {
        return $this->access->hasScope($user, $company->id, 'search.use');
    }

    /**
     * @param  list<string>  $permissions
     */
    private function has(User $user, Company $company, array $permissions): bool
    {
        return $this->access->hasScopes($user, $company->id, $permissions);
    }
}
