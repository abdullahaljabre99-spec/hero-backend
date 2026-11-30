<?php

namespace App\Application\Services\Leave;

use App\Application\Services\TeamScopeService;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Resolves leave access from the active permission grants and current employee organization.
 * Different scope dimensions narrow one another; a company grant never widens a branch grant.
 */
class LeaveScopeResolver
{
    public function __construct(private readonly TeamScopeService $team) {}

    public function hasAccess(User $user, ?int $companyId, string $permission): bool
    {
        return $companyId !== null && $this->employeeIds($user, $companyId, $permission) !== null;
    }

    public function allowsEmployee(User $user, int $companyId, string $permission, int $employeeId): bool
    {
        $employees = $this->employeeIds($user, $companyId, $permission);

        return $employees !== null && $employees->where('employees.id', $employeeId)->exists();
    }

    public function allowsEmployeeWithAnyPermission(User $user, int $companyId, array $permissions, int $employeeId): bool
    {
        foreach ($permissions as $permission) {
            if ($this->allowsEmployee($user, $companyId, $permission, $employeeId)) {
                return true;
            }
        }

        return false;
    }

    public function hasCompanyWideAccess(User $user, int $companyId, string $permission): bool
    {
        $scope = $this->resolve($user, $companyId, $permission);

        return $scope !== null
            && $scope['company']
            && ! $scope['restricted']
            && $scope['branches'] === []
            && $scope['departments'] === []
            && $scope['sections'] === []
            && $scope['managers'] === [];
    }

    public function hasCompanyWideAccessForAnyPermission(User $user, int $companyId, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasCompanyWideAccess($user, $companyId, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The caller must pass a permission the user actually holds and has a valid scope for.
     * The query is always constrained to employees in the route company.
     */
    public function employeeIds(User $user, int $companyId, string $permission): ?Builder
    {
        $scope = $this->resolve($user, $companyId, $permission);
        if ($scope === null) {
            return null;
        }

        $employees = DB::table('employees')->where('employees.company_id', $companyId);
        if ($scope['branches'] !== []) {
            $employees->whereIn('employees.branch_id', $scope['branches']);
        }
        if ($scope['departments'] !== []) {
            $employees->whereIn('employees.department_id', $scope['departments']);
        }
        if ($scope['sections'] !== []) {
            $employees->whereIn('employees.section_id', $scope['sections']);
        }
        if ($scope['manager_restricted']) {
            $employees->whereIn('employees.id', $scope['managers']);
        }

        return $employees->select('employees.id');
    }

    public function requireEmployeeIds(User $user, int $companyId, string $permission): Builder
    {
        $employees = $this->employeeIds($user, $companyId, $permission);
        if ($employees === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return $employees;
    }

    /**
     * @return array{company: bool, restricted: bool, manager_restricted: bool, branches: list<int>, departments: list<int>, sections: list<int>, managers: list<int>}|null
     */
    private function resolve(User $user, int $companyId, string $permission): ?array
    {
        if ($user->company_id === null
            || (int) $user->company_id !== $companyId
            || ! $user->hasPermission($permission, $companyId)) {
            return null;
        }

        $rows = $this->permissionScopes($user, $companyId, $permission);
        if ($rows === null || $rows->isEmpty()) {
            return null;
        }

        $scope = [
            'company' => false,
            'restricted' => false,
            'manager_restricted' => false,
            'branches' => [],
            'departments' => [],
            'sections' => [],
            'managers' => [],
        ];

        foreach ($rows as $row) {
            if (($row->scope_id === null && $row->scope_key === null && $row->target === null)
                || ($row->scope_id === null && $row->scope_key === DataScopeType::COMPANY && $row->target === null)) {
                $scope['company'] = true;

                continue;
            }

            if ($row->scope_id === null || $row->scope_key === null || ! (bool) $row->scope_active) {
                return null;
            }

            if ($row->scope_key === DataScopeType::COMPANY) {
                if ($row->target !== null) {
                    return null;
                }
                $scope['company'] = true;

                continue;
            }

            if ($row->scope_key === DataScopeType::EMPLOYEES_UNDER_MANAGER) {
                $scope['restricted'] = true;
                $scope['manager_restricted'] = true;
                if ($user->employee_id === null
                    || ($row->target !== null && (int) $row->target !== (int) $user->employee_id)
                    || ! DB::table('employees')
                        ->where('company_id', $companyId)
                        ->where('id', $user->employee_id)
                        ->exists()) {
                    return null;
                }

                $scope['managers'] = array_merge(
                    $scope['managers'],
                    $this->team->directReportIds($companyId, (int) $user->employee_id),
                );

                continue;
            }

            $scope['restricted'] = true;
            $target = $row->target !== null ? (int) $row->target : null;
            if ($target === null || $target < 1) {
                return null;
            }

            $targetTable = match ($row->scope_key) {
                DataScopeType::BRANCH => 'branches',
                DataScopeType::DEPARTMENT => 'departments',
                DataScopeType::SECTION => 'sections',
                default => null,
            };
            if ($targetTable === null
                || ! DB::table($targetTable)->where('company_id', $companyId)->where('id', $target)->exists()) {
                return null;
            }

            $scope[match ($row->scope_key) {
                DataScopeType::BRANCH => 'branches',
                DataScopeType::DEPARTMENT => 'departments',
                DataScopeType::SECTION => 'sections',
            }][] = $target;
        }

        $scope['branches'] = array_values(array_unique($scope['branches']));
        $scope['departments'] = array_values(array_unique($scope['departments']));
        $scope['sections'] = array_values(array_unique($scope['sections']));
        $scope['managers'] = array_values(array_unique($scope['managers']));

        if ($user->hasPermission('employees.scope.direct_reports', $companyId)) {
            $scope['restricted'] = true;
            $scope['manager_restricted'] = true;
            $managerRows = $this->permissionScopes($user, $companyId, 'employees.scope.direct_reports');
            if ($managerRows === null || $user->employee_id === null
                || ! DB::table('employees')->where('company_id', $companyId)->where('id', $user->employee_id)->exists()) {
                return null;
            }

            foreach ($managerRows as $row) {
                if ($row->scope_id === null
                    || $row->scope_key !== DataScopeType::EMPLOYEES_UNDER_MANAGER
                    || ! (bool) $row->scope_active
                    || ($row->target !== null && (int) $row->target !== (int) $user->employee_id)) {
                    return null;
                }
            }

            $directReports = $this->team->directReportIds($companyId, (int) $user->employee_id);
            $scope['managers'] = $scope['managers'] === []
                ? $directReports
                : array_values(array_intersect($scope['managers'], $directReports));
        }

        return $scope;
    }

    private function permissionScopes(User $user, int $companyId, string $permission)
    {
        $rows = DB::table('user_roles as ur')
            ->join('roles as active_role', 'active_role.id', '=', 'ur.role_id')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->leftJoin('role_permission_scopes as rps', 'rps.role_permission_id', '=', 'rp.id')
            ->leftJoin('data_scope_types as dst', 'dst.id', '=', 'rps.data_scope_type_id')
            ->where('ur.user_id', $user->id)
            ->where('ur.company_id', $companyId)
            ->where('active_role.company_id', $companyId)
            ->where('active_role.status', 'active')
            ->where('p.status', 'active')
            ->where('p.key', $permission)
            ->get([
                'rps.id as scope_id',
                'dst.key as scope_key',
                'dst.is_active as scope_active',
                'rps.scope_target_id as target',
            ]);

        if ($rows->isEmpty()) {
            return collect([(object) [
                'scope_id' => null,
                'scope_key' => DataScopeType::COMPANY,
                'scope_active' => true,
                'target' => null,
            ]]);
        }

        return $rows;
    }
}
