<?php

namespace App\Application\Services\Attendance;

use App\Application\Services\TeamScopeService;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AttendanceBranchScopeResolver
{
    public function resolve(User $user, int $companyId, array $permissions): ?AttendanceBranchScope
    {
        if ($user->company_id === null || (int) $user->company_id !== $companyId || $permissions === []) {
            return null;
        }

        $grantedPermissions = array_values(array_filter(
            array_unique($permissions),
            fn (string $permission): bool => $user->hasPermission($permission, $companyId),
        ));

        if ($grantedPermissions === []) {
            return null;
        }

        $scopePermissions = $grantedPermissions;
        if ($user->hasPermission(Permission::DIRECT_REPORTS_SCOPE, $companyId)) {
            $scopePermissions[] = Permission::DIRECT_REPORTS_SCOPE;
        }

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
            ->whereIn('p.key', array_unique($scopePermissions))
            ->get([
                'p.key as permission_key',
                'rps.id as scope_id',
                'dst.key as scope_key',
                'dst.is_active as scope_active',
                'rps.scope_target_id as target',
            ]);

        $permissionBranchIds = [];

        foreach ($rows->groupBy('permission_key') as $permission => $permissionScopes) {
            $branchIds = [];
            $companyWide = false;

            foreach ($permissionScopes as $scope) {
                if ($scope->scope_id === null && $scope->scope_key === null && $scope->target === null) {
                    $companyWide = true;

                    continue;
                }

                if ($scope->scope_id === null || $scope->scope_key === null || ! (bool) $scope->scope_active) {
                    return null;
                }

                if ($scope->scope_key === DataScopeType::COMPANY) {
                    if ($scope->target !== null) {
                        return null;
                    }

                    $companyWide = true;

                    continue;
                }

                $scopeBranchIds = $this->branchesForScope(
                    $user,
                    $companyId,
                    $scope->scope_key,
                    $scope->target !== null ? (int) $scope->target : null,
                );

                if ($scopeBranchIds === null) {
                    return null;
                }

                $branchIds = array_merge($branchIds, $scopeBranchIds);
            }

            $permissionBranchIds[$permission] = $companyWide ? null : array_values(array_unique($branchIds));
        }

        foreach (array_unique($scopePermissions) as $permission) {
            if (! array_key_exists($permission, $permissionBranchIds)) {
                $permissionBranchIds[$permission] = null;
            }
        }

        $allowedBranchIds = null;
        foreach (array_unique($scopePermissions) as $permission) {
            $branchIds = $permissionBranchIds[$permission];
            if ($branchIds !== null) {
                $allowedBranchIds = $allowedBranchIds === null
                    ? $branchIds
                    : array_values(array_intersect($allowedBranchIds, $branchIds));
            }
        }

        return $rows->isEmpty()
            ? null
            : new AttendanceBranchScope($companyId, $allowedBranchIds);
    }

    public function allowsDevice(User $user, int $companyId, int $deviceCompanyId, ?int $branchId, array $permissions): bool
    {
        if ($deviceCompanyId !== $companyId) {
            return false;
        }

        return $this->resolve($user, $companyId, $permissions)?->allowsBranch($branchId) ?? false;
    }

    public function allowsPrinter(User $user, AttendancePrinter $printer, array $permissions): bool
    {
        $scope = $this->resolve($user, (int) $printer->company_id, $permissions);
        if ($scope === null
            || ! $scope->allowsBranch($printer->branch_id !== null ? (int) $printer->branch_id : null)) {
            return false;
        }

        return $this->allowsLinkedDevice($scope, (int) $printer->company_id, $printer->device_id);
    }

    public function allowsPrintJob(User $user, AttendancePrintJob $job, array $permissions): bool
    {
        $scope = $this->resolve($user, (int) $job->company_id, $permissions);
        if ($scope === null) {
            return false;
        }

        $movement = AttendanceRawMovement::query()
            ->where('company_id', $job->company_id)
            ->whereKey($job->raw_movement_id)
            ->first(['company_id', 'branch_id', 'device_id']);

        if ($movement === null
            || ! $scope->allowsBranch($movement->branch_id !== null ? (int) $movement->branch_id : null)
            || ! $this->allowsLinkedDevice($scope, (int) $job->company_id, $movement->device_id)) {
            return false;
        }

        if ($job->printer_id === null) {
            return true;
        }

        $printer = AttendancePrinter::withTrashed()
            ->where('company_id', $job->company_id)
            ->whereKey($job->printer_id)
            ->first(['company_id', 'branch_id', 'device_id']);

        return $printer !== null
            && $scope->allowsBranch($printer->branch_id !== null ? (int) $printer->branch_id : null)
            && $this->allowsLinkedDevice($scope, (int) $job->company_id, $printer->device_id);
    }

    public function authorizeBranch(User $user, int $companyId, ?int $branchId, array $permissions): void
    {
        abort_unless($this->resolve($user, $companyId, $permissions)?->allowsBranch($branchId) ?? false, 403);
    }

    public function constrain(Builder $query, User $user, int $companyId, array $permissions, string $branchColumn = 'branch_id'): Builder
    {
        $scope = $this->resolve($user, $companyId, $permissions);
        abort_unless($scope !== null, 403);

        return $scope->applyTo($query, $branchColumn);
    }

    /**
     * @return list<int>|null Null means the scope type is unsupported or invalid.
     */
    private function branchesForScope(User $user, int $companyId, string $scopeKey, ?int $target): ?array
    {
        return match ($scopeKey) {
            DataScopeType::BRANCH => $this->branchTarget($companyId, $target),
            DataScopeType::DEPARTMENT => $this->departmentBranches($companyId, $target),
            DataScopeType::SECTION => $this->sectionBranches($companyId, $target),
            DataScopeType::EMPLOYEES_UNDER_MANAGER => $this->managerBranches($user, $companyId, $target),
            default => null,
        };
    }

    /** @return list<int>|null */
    private function branchTarget(int $companyId, ?int $target): ?array
    {
        if ($target === null || ! DB::table('branches')->where('company_id', $companyId)->where('id', $target)->exists()) {
            return null;
        }

        return [$target];
    }

    /** @return list<int>|null */
    private function departmentBranches(int $companyId, ?int $target): ?array
    {
        if ($target === null) {
            return null;
        }

        $department = DB::table('departments')
            ->where('company_id', $companyId)
            ->where('id', $target)
            ->first(['branch_id']);

        if ($department === null) {
            return null;
        }

        if ($department->branch_id === null) {
            return [];
        }

        return $this->branchTarget($companyId, (int) $department->branch_id);
    }

    /** @return list<int>|null */
    private function sectionBranches(int $companyId, ?int $target): ?array
    {
        if ($target === null) {
            return null;
        }

        $section = DB::table('sections as s')
            ->join('departments as d', 'd.id', '=', 's.department_id')
            ->where('s.company_id', $companyId)
            ->where('s.id', $target)
            ->where('d.company_id', $companyId)
            ->first(['d.branch_id']);

        if ($section === null) {
            return null;
        }

        if ($section->branch_id === null) {
            return [];
        }

        return $this->branchTarget($companyId, (int) $section->branch_id);
    }

    /** @return list<int>|null */
    private function managerBranches(User $user, int $companyId, ?int $target): ?array
    {
        if ($user->employee_id === null
            || ($target !== null && $target !== (int) $user->employee_id)
            || ! DB::table('employees')->where('company_id', $companyId)->where('id', $user->employee_id)->exists()) {
            return null;
        }

        $employeeIds = app(TeamScopeService::class)->directReportIds($companyId, (int) $user->employee_id);

        return DB::table('employees')
            ->where('company_id', $companyId)
            ->whereIn('id', $employeeIds)
            ->whereNotNull('branch_id')
            ->pluck('branch_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function allowsLinkedDevice(AttendanceBranchScope $scope, int $companyId, ?int $deviceId): bool
    {
        if ($deviceId === null) {
            return true;
        }

        $device = AttendanceDevice::withTrashed()
            ->where('company_id', $companyId)
            ->whereKey($deviceId)
            ->first(['company_id', 'branch_id']);

        return $device !== null
            && $scope->allowsBranch($device->branch_id !== null ? (int) $device->branch_id : null);
    }
}
