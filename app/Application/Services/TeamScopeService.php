<?php

namespace App\Application\Services;

use App\Domain\Employee\Models\Employee;

/**
 * Resolves current manager relationships within one company. Direct team
 * access and explicitly recursive reporting scopes use separate methods.
 */
class TeamScopeService
{
    /**
     * @return list<int>
     */
    public function directReportIds(int $companyId, int $managerEmployeeId): array
    {
        $managerExists = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($managerEmployeeId)
            ->whereNull('termination_date')
            ->whereNotIn('status', ['terminated', 'resigned', 'inactive'])
            ->exists();

        if (! $managerExists) {
            return [];
        }

        return Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('manager_id', $managerEmployeeId)
            ->whereNull('termination_date')
            ->whereNotIn('status', ['terminated', 'resigned', 'inactive'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Recursive scope for reporting callers that explicitly include indirect reports.
     *
     * @return list<int>
     */
    public function reportingTreeIds(int $companyId, int $managerEmployeeId): array
    {
        $managerExists = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($managerEmployeeId)
            ->exists();

        if (! $managerExists) {
            return [];
        }

        $visited = [$managerEmployeeId => true];
        $frontier = [$managerEmployeeId];
        $team = [];

        while ($frontier !== []) {
            $next = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('manager_id', $frontier)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $frontier = [];
            foreach ($next as $id) {
                if (! isset($visited[$id])) {
                    $visited[$id] = true;
                    $team[] = $id;
                    $frontier[] = $id;
                }
            }
        }

        return $team;
    }

    public function isInScope(int $companyId, int $managerEmployeeId, int $employeeId): bool
    {
        return in_array($employeeId, $this->directReportIds($companyId, $managerEmployeeId), true);
    }
}
