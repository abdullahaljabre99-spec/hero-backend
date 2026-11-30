<?php

namespace App\Application\Services\Reporting;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\Services\TeamScopeService;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Authorization and data-scope resolution for Phase 15. Reuses the existing
 * User::hasPermission() mechanism and the Phase 3 role_permission_scopes
 * vocabulary; introduces no parallel permission system. Company identity is
 * always the route company, and the user must belong to it (no platform
 * bypass: reports never read across companies).
 */
class ReportAccess
{
    public function __construct(private readonly TeamScopeService $team) {}

    public function can(User $user, int $companyId, string $permission): bool
    {
        return $user->company_id !== null
            && (int) $user->company_id === $companyId
            && $user->hasPermission($permission, $companyId);
    }

    /**
     * @throws AuthorizationException
     */
    public function authorize(User $user, int $companyId, string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            if (! $this->hasScope($user, $companyId, $permission)) {
                throw new AuthorizationException('You do not have permission to perform this action.');
            }
        }
    }

    /**
     * The employees the user may see under the given permission grant.
     * Missing permission or invalid scope metadata is an authorization failure.
     */
    public function scopeFor(User $user, int $companyId, string $permission): EmployeeScope
    {
        return $this->scopeForPermissions($user, $companyId, [$permission]);
    }

    public function hasScope(
        User $user,
        int $companyId,
        string $permission,
        bool $lockForUpdate = false,
    ): bool {
        return $this->hasScopes($user, $companyId, [$permission], $lockForUpdate);
    }

    /**
     * The employee set authorized by every required permission.
     *
     * @param  list<string>  $permissions
     */
    public function scopeForPermissions(User $user, int $companyId, array $permissions): EmployeeScope
    {
        $scopes = $this->resolveScopes($user, $companyId, $permissions);

        return $scopes === null ? new EmployeeScope(false) : EmployeeScope::intersection($scopes);
    }

    /**
     * Resolve the intersection of every available grant scope.
     *
     * Missing or invalid grants do not contribute access; another valid
     * permission may still authorize the operation.
     *
     * @param  list<string>  $permissions
     */
    public function scopeForAvailablePermissions(User $user, int $companyId, array $permissions): ?EmployeeScope
    {
        $scopes = [];
        foreach (array_unique($permissions) as $permission) {
            $scope = $this->resolveScope($user, $companyId, $permission);
            if ($scope !== null) {
                $scopes[] = $scope;
            }
        }

        return $scopes === [] ? null : EmployeeScope::intersection($scopes);
    }

    /**
     * Resolve every active grant the user holds from the given permissions.
     * A malformed grant fails the whole resolution instead of being ignored
     * in favor of a broader permission.
     *
     * @param  list<string>  $permissions
     */
    public function scopeForGrantedPermissions(User $user, int $companyId, array $permissions): ?EmployeeScope
    {
        $grantedPermissions = [];
        foreach (array_unique($permissions) as $permission) {
            if ($this->can($user, $companyId, $permission)) {
                $grantedPermissions[] = $permission;
            }
        }

        if ($grantedPermissions === []) {
            return null;
        }

        $scopes = $this->resolveScopes($user, $companyId, $grantedPermissions);

        return $scopes === null ? null : EmployeeScope::intersection($scopes);
    }

    /**
     * Resolve alternative permission grants as a union while retaining the
     * scope intersection required within each grant.
     *
     * @param  list<string>  $permissions
     */
    public function scopeForAnyGrantedPermissions(
        User $user,
        int $companyId,
        array $permissions,
        bool $lockForUpdate = false,
    ): ?EmployeeScope {
        $scopes = [];
        foreach (array_unique($permissions) as $permission) {
            if (! $this->can($user, $companyId, $permission)) {
                continue;
            }

            $resolved = $this->resolveScopes($user, $companyId, [$permission], $lockForUpdate);
            if ($resolved === null) {
                return null;
            }

            $scopes[] = EmployeeScope::intersection($resolved);
        }

        if ($scopes === []) {
            return null;
        }

        $scope = EmployeeScope::union($scopes);
        $directManagerScope = $this->requiredDirectManagerScope($user, $companyId, $lockForUpdate);

        return $directManagerScope === null
            ? $scope
            : EmployeeScope::intersection([$scope, $directManagerScope]);
    }

    /**
     * Apply payroll employee access before records are loaded or paginated.
     *
     * @param  list<string>  $permissions
     *
     * @throws AuthorizationException
     */
    public function constrainPayrollEmployeeRecords(
        EloquentBuilder $records,
        User $user,
        int $companyId,
        array $permissions,
    ): EloquentBuilder {
        return $records
            ->whereIn(
                'payroll_employee_records.employee_id',
                $this->employeeIdsForAnyGrantedPermissions($user, $companyId, $permissions),
            )
            ->where('payroll_employee_records.company_id', $companyId);
    }

    /**
     * Return the employee-id subquery for alternative grants.
     *
     * @param  list<string>  $permissions
     *
     * @throws AuthorizationException
     */
    public function employeeIdsForAnyGrantedPermissions(
        User $user,
        int $companyId,
        array $permissions,
    ): QueryBuilder {
        $scope = $this->scopeForAnyGrantedPermissions($user, $companyId, $permissions);
        if ($scope === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return $scope->constrain(
            DB::table('employees')->where('employees.company_id', $companyId),
            'employees.',
        )->select('employees.id');
    }

    /**
     * Verify a scope covers every employee in a target set before a
     * whole-period operation mutates the period.
     */
    public function scopeCoversEmployeeIds(
        User $user,
        int $companyId,
        string $permission,
        QueryBuilder $targetEmployeeIds,
        string $targetColumn,
    ): bool {
        if (! $this->hasScope($user, $companyId, $permission)) {
            return false;
        }

        $scope = $this->scopeFor($user, $companyId, $permission);
        $directManagerScope = $this->requiredDirectManagerScope($user, $companyId);
        if ($directManagerScope !== null) {
            $scope = EmployeeScope::intersection([$scope, $directManagerScope]);
        }

        if ($scope->isEmpty()) {
            return false;
        }

        $authorizedEmployeeIds = $scope->constrain(
            DB::table('employees')->where('employees.company_id', $companyId),
            'employees.',
        )->select('employees.id');

        return ! DB::query()
            ->fromSub($targetEmployeeIds, 'payroll_targets')
            ->whereNotIn('payroll_targets.'.$targetColumn, $authorizedEmployeeIds)
            ->exists();
    }

    /**
     * Check an employee against all valid scopes for active grants the user holds.
     *
     * @param  list<string>  $permissions
     */
    public function canSeeEmployeeWithinGrantedPermissions(
        User $user,
        int $companyId,
        array $permissions,
        int $employeeId,
    ): bool {
        $scope = $this->scopeForGrantedPermissions($user, $companyId, $permissions);
        if ($scope === null) {
            return false;
        }

        return $scope
            ->constrain(DB::table('employees')->where('company_id', $companyId), 'employees.')
            ->where('employees.id', $employeeId)
            ->exists();
    }

    /**
     * Check alternative permission grants without intersecting their ordinary scopes.
     * An explicit employees-under-manager scope remains mandatory across all grants.
     *
     * @param  list<string>  $permissions
     */
    public function canSeeEmployeeWithinAnyGrantedPermission(
        User $user,
        int $companyId,
        array $permissions,
        int $employeeId,
        bool $lockForUpdate = false,
    ): bool {
        if (! $this->satisfiesDirectManagerRestriction($user, $companyId, $employeeId, $lockForUpdate)) {
            return false;
        }

        foreach (array_unique($permissions) as $permission) {
            if (! $this->hasScope($user, $companyId, $permission, $lockForUpdate)) {
                continue;
            }

            $scope = $this->resolveScope($user, $companyId, $permission, $lockForUpdate);
            if ($scope === null) {
                continue;
            }

            if ($scope
                ->constrain(DB::table('employees')->where('company_id', $companyId), 'employees.')
                ->where('employees.id', $employeeId)
                ->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check a proposed organizational destination against active grants.
     *
     * This resolves only the requested operation's grant. Direct-manager
     * employee restrictions are applied separately when an operation has a
     * source employee; they are never destination grants.
     *
     * @param  array{branch_id?: int|null, department_id?: int|null, section_id?: int|null}  $organization
     */
    public function canAccessOrganizationDestination(
        User $user,
        int $companyId,
        string $permission,
        array $organization,
        bool $lockForUpdate = false,
    ): bool {
        $scope = $this->resolveScope($user, $companyId, $permission, $lockForUpdate);
        if ($scope === null) {
            return false;
        }

        return $this->scopeAllowsOrganizationDestination($scope, $organization);
    }

    /**
     * Check an employee-creation destination against every active grant.
     * Scope IDs within one dimension are alternatives, while each granted
     * organizational dimension is mandatory.
     *
     * @param  array{company_id?: int|null, branch_id?: int|null, department_id?: int|null, section_id?: int|null}  $organization
     */
    public function canAccessEmployeeCreationDestination(
        User $user,
        int $companyId,
        string $permission,
        array $organization,
        bool $lockForUpdate = false,
    ): bool {
        if (array_key_exists('company_id', $organization)) {
            $destinationCompanyId = filter_var($organization['company_id'], FILTER_VALIDATE_INT);
            if ($destinationCompanyId === false || $destinationCompanyId !== $companyId) {
                return false;
            }
        }

        $constraints = $this->employeeCreationDestinationConstraints(
            $user,
            $companyId,
            $permission,
            $lockForUpdate,
        );
        if ($constraints === null) {
            return false;
        }

        foreach ([
            'branch_id' => $constraints['branch_ids'],
            'department_id' => $constraints['department_ids'],
            'section_id' => $constraints['section_ids'],
        ] as $field => $ids) {
            if ($ids !== []
                && (! isset($organization[$field])
                    || ! in_array((int) $organization[$field], $ids, true))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a permission has a valid scope that can authorize an employee
     * destination. Employee-only scopes are not destination scopes.
     */
    public function hasEmployeeCreationDestinationScope(
        User $user,
        int $companyId,
        string $permission,
    ): bool {
        return $this->employeeCreationDestinationConstraints($user, $companyId, $permission) !== null;
    }

    /**
     * Resolve destination restrictions from active grants without letting a
     * company-wide or single-dimension grant erase another restriction.
     *
     * @return array{company_wide: bool, branch_ids: list<int>, department_ids: list<int>, section_ids: list<int>}|null
     */
    private function employeeCreationDestinationConstraints(
        User $user,
        int $companyId,
        string $permission,
        bool $lockForUpdate = false,
    ): ?array {
        if (! $this->hasScope($user, $companyId, $permission, $lockForUpdate)) {
            return null;
        }

        $rows = $this->employeeCreationPermissionScopeRows(
            $user,
            $companyId,
            $permission,
            $lockForUpdate,
        );
        if ($rows === null || $rows->isEmpty()) {
            return null;
        }

        $branches = $departments = $sections = [];
        $companyWide = false;

        foreach ($rows as $row) {
            if (($row->scope_id === null && $row->scope_key === null && $row->target === null)
                || ($row->scope_id === null && $row->scope_key === DataScopeType::COMPANY && $row->target === null)) {
                $companyWide = true;

                continue;
            }

            if ($row->scope_id === null || $row->scope_key === null || ! (bool) $row->scope_active) {
                return null;
            }

            if ($row->scope_key === DataScopeType::COMPANY) {
                if ($row->target !== null) {
                    return null;
                }
                $companyWide = true;

                continue;
            }

            $target = $row->target !== null ? (int) $row->target : null;
            switch ($row->scope_key) {
                case DataScopeType::BRANCH:
                    if ($target === null || ! $this->activeOrganizationScopeTargetExists('branches', $companyId, $target, $lockForUpdate)) {
                        return null;
                    }
                    $branches[] = $target;
                    break;
                case DataScopeType::DEPARTMENT:
                    if ($target === null || ! $this->activeOrganizationScopeTargetExists('departments', $companyId, $target, $lockForUpdate)) {
                        return null;
                    }
                    $departments[] = $target;
                    break;
                case DataScopeType::SECTION:
                    if ($target === null || ! $this->activeOrganizationScopeTargetExists('sections', $companyId, $target, $lockForUpdate)) {
                        return null;
                    }
                    $sections[] = $target;
                    break;
                case DataScopeType::EMPLOYEES_UNDER_MANAGER:
                    break;
                default:
                    return null;
            }
        }

        if (! $companyWide && $branches === [] && $departments === [] && $sections === []) {
            return null;
        }

        return [
            'company_wide' => $companyWide,
            'branch_ids' => array_values(array_unique($branches)),
            'department_ids' => array_values(array_unique($departments)),
            'section_ids' => array_values(array_unique($sections)),
        ];
    }

    private function employeeCreationPermissionScopeRows(
        User $user,
        int $companyId,
        string $permission,
        bool $lockForUpdate,
    ): ?Collection {
        if ($lockForUpdate) {
            return $this->lockedPermissionScopeRows($user, $companyId, $permission);
        }

        if (! $this->can($user, $companyId, $permission)) {
            return null;
        }

        return DB::table('user_roles as ur')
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
                'rp.id as role_permission_id',
                'rps.id as scope_id',
                'dst.key as scope_key',
                'dst.is_active as scope_active',
                'rps.scope_target_id as target',
            ]);
    }

    private function activeOrganizationScopeTargetExists(
        string $table,
        int $companyId,
        int $targetId,
        bool $lockForUpdate,
    ): bool {
        $query = DB::table($table)
            ->where('company_id', $companyId)
            ->where('id', $targetId)
            ->where('status', 'active');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first(['id']) !== null;
    }

    /**
     * Whether an active operation grant contains a destination-capable scope.
     * Employee-view scopes alone, including employees_under_manager, do not.
     */
    public function hasOrganizationDestinationScope(
        User $user,
        int $companyId,
        string $permission,
    ): bool {
        if (! $this->hasScope($user, $companyId, $permission)) {
            return false;
        }

        $scope = $this->resolveScope($user, $companyId, $permission);

        return $scope !== null
            && ($scope->companyWide
                || $scope->branchIds !== []
                || $scope->departmentIds !== []
                || $scope->sectionIds !== []);
    }

    /**
     * @param  array{branch_id?: int|null, department_id?: int|null, section_id?: int|null}  $organization
     */
    private function scopeAllowsOrganizationDestination(EmployeeScope $scope, array $organization): bool
    {
        if ($scope->companyWide) {
            return true;
        }

        foreach ([
            'branch_id' => $scope->branchIds,
            'department_id' => $scope->departmentIds,
            'section_id' => $scope->sectionIds,
        ] as $field => $ids) {
            if ($ids !== []
                && isset($organization[$field])
                && in_array((int) $organization[$field], $ids, true)) {
                return true;
            }
        }

        return false;
    }

    private function satisfiesDirectManagerRestriction(
        User $user,
        int $companyId,
        int $employeeId,
        bool $lockForUpdate = false,
    ): bool {
        $scope = $this->requiredDirectManagerScope($user, $companyId, $lockForUpdate);
        if ($scope === null) {
            return true;
        }

        if ($scope->isEmpty()) {
            return false;
        }

        $managerEmployeeId = $scope->managerEmployeeId();
        if ($managerEmployeeId === null) {
            return false;
        }

        return $this->team->isInScope($companyId, $managerEmployeeId, $employeeId);
    }

    /**
     * Check an employee against the combined scopes of available permission grants.
     *
     * @param  list<string>  $permissions
     */
    public function canSeeEmployeeWithinAvailablePermissions(
        User $user,
        int $companyId,
        array $permissions,
        int $employeeId,
    ): bool {
        $scope = $this->scopeForAvailablePermissions($user, $companyId, $permissions);
        if ($scope === null) {
            return false;
        }

        return $scope
            ->constrain(DB::table('employees')->where('company_id', $companyId), 'employees.')
            ->where('employees.id', $employeeId)
            ->exists();
    }

    /**
     * Resolve the employee set only when every required permission has a valid
     * scope. Report execution uses this to distinguish denial from empty data.
     *
     * @param  list<string>  $permissions
     *
     * @throws AuthorizationException
     */
    public function requireScopeForPermissions(User $user, int $companyId, array $permissions): EmployeeScope
    {
        $scopes = $this->resolveScopes($user, $companyId, $permissions);
        if ($scopes === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return EmployeeScope::intersection($scopes);
    }

    /**
     * @param  list<string>  $permissions
     * @return list<EmployeeScope>|null
     */
    private function resolveScopes(
        User $user,
        int $companyId,
        array $permissions,
        bool $lockForUpdate = false,
    ): ?array {
        if ($permissions === []) {
            return null;
        }

        $scopes = [];
        foreach (array_unique($permissions) as $permission) {
            $scope = $this->resolveScope($user, $companyId, $permission, $lockForUpdate);
            if ($scope === null) {
                return null;
            }
            $scopes[] = $scope;
        }

        $directManagerScope = $this->requiredDirectManagerScope($user, $companyId, $lockForUpdate);
        if ($directManagerScope?->isEmpty()) {
            return null;
        }
        if ($directManagerScope !== null) {
            $scopes[] = $directManagerScope;
        }

        return $scopes;
    }

    /**
     * @param  list<string>  $permissions
     */
    public function hasScopes(
        User $user,
        int $companyId,
        array $permissions,
        bool $lockForUpdate = false,
    ): bool {
        return $this->resolveScopes($user, $companyId, $permissions, $lockForUpdate) !== null;
    }

    private function resolveScope(
        User $user,
        int $companyId,
        string $permission,
        bool $lockForUpdate = false,
    ): ?EmployeeScope {
        if ($lockForUpdate) {
            return $this->resolveLockedScope($user, $companyId, $permission);
        }

        if (! $this->can($user, $companyId, $permission)) {
            return null;
        }

        $query = DB::table('user_roles as ur')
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
            ->where('p.key', $permission);

        $rows = $query->get([
            'rp.id as role_permission_id',
            'rps.id as scope_id',
            'dst.key as scope_key',
            'dst.is_active as scope_active',
            'rps.scope_target_id as target',
        ]);

        return $this->scopeFromRows($user, $companyId, $rows);
    }

    private function resolveLockedScope(User $user, int $companyId, string $permission): ?EmployeeScope
    {
        $rows = $this->lockedPermissionScopeRows($user, $companyId, $permission);

        return $rows === null ? null : $this->scopeFromRows($user, $companyId, $rows, true);
    }

    private function lockedPermissionScopeRows(
        User $user,
        int $companyId,
        string $permission,
    ): ?Collection {
        $rolePermissionIds = DB::table('user_roles as ur')
            ->join('roles as active_role', 'active_role.id', '=', 'ur.role_id')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $user->id)
            ->where('ur.company_id', $companyId)
            ->where('active_role.company_id', $companyId)
            ->where('active_role.status', 'active')
            ->where('p.status', 'active')
            ->where('p.key', $permission)
            ->lockForUpdate()
            ->get(['rp.id'])
            ->pluck('id')
            ->unique()
            ->values()
            ->all();

        if ($rolePermissionIds === []) {
            return null;
        }

        $scopeRows = DB::table('role_permission_scopes')
            ->whereIn('role_permission_id', $rolePermissionIds)
            ->lockForUpdate()
            ->get(['id as scope_id', 'role_permission_id', 'data_scope_type_id', 'scope_target_id as target']);

        $scopeTypeIds = $scopeRows->pluck('data_scope_type_id')->filter()->unique()->values()->all();
        $scopeTypes = $scopeTypeIds === []
            ? collect()
            : DB::table('data_scope_types')
                ->whereIn('id', $scopeTypeIds)
                ->lockForUpdate()
                ->get(['id', 'key', 'is_active'])
                ->keyBy('id');

        $rows = collect();
        foreach ($rolePermissionIds as $rolePermissionId) {
            $grantScopes = $scopeRows->where('role_permission_id', $rolePermissionId);
            if ($grantScopes->isEmpty()) {
                $rows->push((object) [
                    'role_permission_id' => $rolePermissionId,
                    'scope_id' => null,
                    'scope_key' => null,
                    'scope_active' => null,
                    'target' => null,
                ]);

                continue;
            }

            foreach ($grantScopes as $scopeRow) {
                $scopeType = $scopeRow->data_scope_type_id === null
                    ? null
                    : $scopeTypes->get($scopeRow->data_scope_type_id);
                $rows->push((object) [
                    'role_permission_id' => $rolePermissionId,
                    'scope_id' => $scopeRow->scope_id,
                    'scope_key' => $scopeType?->key,
                    'scope_active' => $scopeType?->is_active,
                    'target' => $scopeRow->target,
                ]);
            }
        }

        return $rows;
    }

    private function scopeFromRows(
        User $user,
        int $companyId,
        Collection $rows,
        bool $lockForUpdate = false,
    ): ?EmployeeScope {
        if ($rows->isEmpty()) {
            return null;
        }

        $branches = $departments = $sections = $employees = [];
        $managerEmployeeId = null;
        $companyWide = false;

        foreach ($rows as $row) {
            if (($row->scope_id === null && $row->scope_key === null && $row->target === null)
                || ($row->scope_id === null && $row->scope_key === DataScopeType::COMPANY && $row->target === null)) {
                $companyWide = true;

                continue;
            }

            if ($row->scope_id === null
                || $row->scope_key === null
                || ! (bool) $row->scope_active) {
                return null;
            }

            if ($row->scope_key === DataScopeType::COMPANY) {
                if ($row->target !== null) {
                    return null;
                }
                $companyWide = true;

                continue;
            }

            $target = $row->target !== null ? (int) $row->target : null;

            switch ($row->scope_key) {
                case DataScopeType::BRANCH:
                    if ($target === null || ! $this->scopeTargetExists('branches', $companyId, $target, $lockForUpdate)) {
                        return null;
                    }
                    $branches[] = $target;
                    break;
                case DataScopeType::DEPARTMENT:
                    if ($target === null || ! $this->scopeTargetExists('departments', $companyId, $target, $lockForUpdate)) {
                        return null;
                    }
                    $departments[] = $target;
                    break;
                case DataScopeType::SECTION:
                    if ($target === null || ! $this->scopeTargetExists('sections', $companyId, $target, $lockForUpdate)) {
                        return null;
                    }
                    $sections[] = $target;
                    break;
                case DataScopeType::EMPLOYEES_UNDER_MANAGER:
                    if ($user->employee_id === null
                        || ($target !== null && $target !== (int) $user->employee_id)
                        || ! $this->scopeTargetExists('employees', $companyId, (int) $user->employee_id, $lockForUpdate)) {
                        return null;
                    }

                    $managerEmployeeId = (int) $user->employee_id;
                    break;
                default:
                    return null;
            }
        }

        $scope = $companyWide && $managerEmployeeId === null ? EmployeeScope::company() : new EmployeeScope(
            false,
            array_values(array_unique($branches)),
            array_values(array_unique($departments)),
            array_values(array_unique($sections)),
            array_values(array_unique($employees)),
            managerEmployeeId: $managerEmployeeId,
        );

        return $scope;
    }

    /**
     * An explicit permission grant makes the direct-manager restriction
     * mandatory. Its own employees-under-manager scope row supplies the
     * validated target; absence or invalidity denies every employee scope.
     */
    private function requiredDirectManagerScope(
        User $user,
        int $companyId,
        bool $lockForUpdate = false,
    ): ?EmployeeScope {
        if ($lockForUpdate) {
            $rows = $this->lockedPermissionScopeRows(
                $user,
                $companyId,
                Permission::DIRECT_REPORTS_SCOPE,
            );
            if ($rows === null) {
                return null;
            }
            if ($user->employee_id === null) {
                return new EmployeeScope(false);
            }

            foreach ($rows->groupBy('role_permission_id') as $grantScopes) {
                if ($grantScopes->count() !== 1) {
                    return new EmployeeScope(false);
                }

                $scope = $grantScopes->first();
                if ($scope->scope_id === null
                    || $scope->scope_key !== DataScopeType::EMPLOYEES_UNDER_MANAGER
                    || ! (bool) $scope->scope_active
                    || ($scope->target !== null && (int) $scope->target !== (int) $user->employee_id)) {
                    return new EmployeeScope(false);
                }
            }

            if (! $this->scopeTargetExists('employees', $companyId, (int) $user->employee_id, true)) {
                return new EmployeeScope(false);
            }

            return new EmployeeScope(false, managerEmployeeId: (int) $user->employee_id);
        }

        if (! $this->can($user, $companyId, Permission::DIRECT_REPORTS_SCOPE)) {
            return null;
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
            ->where('p.key', Permission::DIRECT_REPORTS_SCOPE)
            ->get([
                'rp.id as role_permission_id',
                'rps.id as scope_id',
                'dst.key as scope_key',
                'dst.is_active as scope_active',
                'rps.scope_target_id as target',
            ]);

        if ($rows->isEmpty() || $user->employee_id === null) {
            return new EmployeeScope(false);
        }

        foreach ($rows->groupBy('role_permission_id') as $grantScopes) {
            if ($grantScopes->count() !== 1) {
                return new EmployeeScope(false);
            }

            $scope = $grantScopes->first();
            if ($scope->scope_id === null
                || $scope->scope_key !== DataScopeType::EMPLOYEES_UNDER_MANAGER
                || ! (bool) $scope->scope_active
                || ($scope->target !== null && (int) $scope->target !== (int) $user->employee_id)) {
                return new EmployeeScope(false);
            }
        }

        if (! $this->scopeTargetExists('employees', $companyId, (int) $user->employee_id)) {
            return new EmployeeScope(false);
        }

        return new EmployeeScope(false, managerEmployeeId: (int) $user->employee_id);
    }

    private function scopeTargetExists(
        string $table,
        int $companyId,
        int $targetId,
        bool $lockForUpdate = false,
    ): bool {
        $query = DB::table($table)
            ->where('company_id', $companyId)
            ->where('id', $targetId);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first(['id']) !== null;
    }

    public function canSeeEmployee(User $user, int $companyId, string $permission, int $employeeId): bool
    {
        if (! $this->can($user, $companyId, $permission)) {
            return false;
        }

        return $this->scopeFor($user, $companyId, $permission)
            ->constrain(DB::table('employees')->where('company_id', $companyId), 'employees.')
            ->where('employees.id', $employeeId)
            ->exists();
    }
}
