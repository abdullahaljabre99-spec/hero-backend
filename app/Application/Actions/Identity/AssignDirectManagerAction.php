<?php

namespace App\Application\Actions\Identity;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\RolePermission;
use App\Domain\Identity\Models\RolePermissionScope;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\UserRole;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AssignDirectManagerAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{user_id: int, company_id: int, role_id: int, employee_id: int}
     */
    public function execute(int $userId, int $companyId, int $roleId, int $employeeId): array
    {
        $user = User::query()->findOrFail($userId);
        if ((int) $user->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'user' => 'The user must belong to the requested company.',
            ]);
        }
        if ($user->status !== 'active') {
            throw ValidationException::withMessages([
                'user' => 'Only active users may be assigned as Direct Managers.',
            ]);
        }

        $employee = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($employeeId)
            ->first();
        if ($employee === null || $employee->status !== 'active') {
            throw ValidationException::withMessages([
                'employee_id' => 'Select an active employee in the requested company.',
            ]);
        }

        return DB::transaction(function () use ($userId, $companyId, $roleId, $employeeId): array {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            if ((int) $user->company_id !== $companyId) {
                throw ValidationException::withMessages([
                    'user' => 'The user must belong to the requested company.',
                ]);
            }
            if ($user->status !== 'active') {
                throw ValidationException::withMessages([
                    'user' => 'Only active users may be assigned as Direct Managers.',
                ]);
            }

            $employee = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereKey($employeeId)
                ->lockForUpdate()
                ->first();
            if ($employee === null || $employee->status !== 'active') {
                throw ValidationException::withMessages([
                    'employee_id' => 'Select an active employee in the requested company.',
                ]);
            }
            if (User::query()
                ->where('employee_id', $employeeId)
                ->where('id', '!=', $userId)
                ->exists()) {
                throw ValidationException::withMessages([
                    'employee_id' => 'This employee is already linked to another user account.',
                ]);
            }

            $role = Role::query()
                ->where('company_id', $companyId)
                ->whereKey($roleId)
                ->lockForUpdate()
                ->first();
            if ($role === null || $role->status !== 'active') {
                throw ValidationException::withMessages([
                    'role_id' => 'Select an active role belonging to the requested company.',
                ]);
            }

            $grant = RolePermission::query()
                ->where('role_id', $role->id)
                ->whereHas('permission', fn ($query) => $query
                    ->where('key', Permission::DIRECT_REPORTS_SCOPE)
                    ->where('status', 'active'))
                ->lockForUpdate()
                ->first();
            if ($grant === null) {
                throw ValidationException::withMessages([
                    'role_id' => 'The selected role must grant the active direct-reports scope permission.',
                ]);
            }

            $scopeType = DataScopeType::query()
                ->where('key', DataScopeType::EMPLOYEES_UNDER_MANAGER)
                ->where('is_active', true)
                ->first();
            if ($scopeType === null) {
                throw ValidationException::withMessages([
                    'role_id' => 'The active employees-under-manager scope type is not configured.',
                ]);
            }

            $scopeRows = RolePermissionScope::query()
                ->where('role_permission_id', $grant->id)
                ->lockForUpdate()
                ->get();
            if ($scopeRows->isEmpty()) {
                RolePermissionScope::query()->create([
                    'role_permission_id' => $grant->id,
                    'data_scope_type_id' => $scopeType->id,
                    'scope_target_id' => null,
                ]);
            } elseif (
                $scopeRows->count() !== 1
                || (int) $scopeRows->first()->data_scope_type_id !== (int) $scopeType->id
                || $scopeRows->first()->scope_target_id !== null
            ) {
                throw ValidationException::withMessages([
                    'role_id' => 'The direct-reports permission must have exactly one NULL-target employees-under-manager scope.',
                ]);
            }

            $oldEmployeeId = $user->employee_id === null ? null : (int) $user->employee_id;
            $assignment = UserRole::query()
                ->where('user_id', $userId)
                ->where('role_id', $role->id)
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();
            $wasAssigned = $assignment !== null;

            if ($oldEmployeeId !== $employeeId) {
                $user->employee_id = $employeeId;
                $user->save();
            }

            if ($assignment === null) {
                UserRole::query()->create([
                    'user_id' => $userId,
                    'role_id' => $role->id,
                    'company_id' => $companyId,
                ]);
            }

            $newValues = [
                'role_id' => (int) $role->id,
                'employee_id' => $employeeId,
                'scope_type' => DataScopeType::EMPLOYEES_UNDER_MANAGER,
                'scope_target_id' => null,
            ];
            $this->audit->record(
                $wasAssigned ? 'identity.direct_manager_assignment.updated' : 'identity.direct_manager_assignment.assigned',
                'user',
                $userId,
                $companyId,
                [
                    'role_id' => $wasAssigned ? (int) $role->id : null,
                    'employee_id' => $oldEmployeeId,
                    'scope_type' => $scopeRows->isEmpty()
                        ? null
                        : DataScopeType::query()->find($scopeRows->first()->data_scope_type_id)?->key,
                    'scope_target_id' => $scopeRows->isEmpty()
                        ? null
                        : $scopeRows->first()->scope_target_id,
                ],
                $newValues,
            );

            return [
                'user_id' => $userId,
                'company_id' => $companyId,
                'role_id' => (int) $role->id,
                'employee_id' => $employeeId,
            ];
        });
    }
}
