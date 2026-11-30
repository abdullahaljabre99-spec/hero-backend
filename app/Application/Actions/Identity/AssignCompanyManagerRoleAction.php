<?php

namespace App\Application\Actions\Identity;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\RolePermission;
use App\Domain\Identity\Models\RolePermissionScope;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\UserInvitation;
use App\Domain\Identity\Models\UserRole;
use App\Domain\Organization\Models\DataScopeType;
use App\Domain\Organization\Models\Department;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AssignCompanyManagerRoleAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{user_id: int, role_id: int, role_code: string, manager_type: string, employee_id: int, scope_type: string, scope_target_id: int|null}
     */
    public function execute(User $target, int $companyId, int $employeeId, string $managerType, User $actor): array
    {
        $profile = config("company_manager_roles.{$managerType}");
        if (! is_array($profile)) {
            throw ValidationException::withMessages([
                'manager_type' => ['نوع دور المدير غير مدعوم.'],
            ]);
        }

        return DB::transaction(function () use ($target, $companyId, $employeeId, $managerType, $profile): array {
            $user = User::query()->lockForUpdate()->findOrFail($target->id);
            if ((int) $user->company_id !== $companyId) {
                throw ValidationException::withMessages([
                    'user' => ['يجب أن ينتمي الحساب إلى الشركة المحددة.'],
                ]);
            }

            if ($user->status !== 'active' && ! UserInvitation::query()
                ->where('user_id', $user->id)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->exists()) {
                throw ValidationException::withMessages([
                    'user' => ['لا يمكن إسناد دور مدير إلا لحساب نشط أو مدعو لم تنتهِ دعوته.'],
                ]);
            }

            $employee = Employee::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereKey($employeeId)
                ->lockForUpdate()
                ->first();

            if ($employee === null || $employee->status !== 'active' || $employee->termination_date !== null) {
                throw ValidationException::withMessages([
                    'employee_id' => ['اختر موظفاً نشطاً من الشركة نفسها.'],
                ]);
            }

            if ($managerType === 'department_manager') {
                $department = $employee->department_id === null
                    ? null
                    : Department::withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('status', 'active')
                        ->find($employee->department_id);

                if ($department === null) {
                    throw ValidationException::withMessages([
                        'employee_id' => ['يجب أن يكون مدير الإدارة مرتبطاً بإدارة نشطة.'],
                    ]);
                }

                $profile['code'] .= '-'.$department->id;
                $profile['name'] .= ' - '.$department->name;
                $scopeTargetId = (int) $department->id;
            } else {
                $scopeTargetId = null;
            }

            if ($user->employee_id !== null && (int) $user->employee_id !== (int) $employee->id) {
                throw ValidationException::withMessages([
                    'employee_id' => ['الحساب مرتبط بسجل موظف آخر.'],
                ]);
            }

            $alreadyLinked = User::query()
                ->where('company_id', $companyId)
                ->where('employee_id', $employee->id)
                ->where('id', '!=', $user->id)
                ->lockForUpdate()
                ->exists();
            if ($alreadyLinked) {
                throw ValidationException::withMessages([
                    'employee_id' => ['الموظف مرتبط بحساب آخر.'],
                ]);
            }

            $permissionIds = Permission::query()
                ->whereIn('key', $profile['permissions'])
                ->where('status', 'active')
                ->pluck('id', 'key');
            $missingPermissions = array_values(array_diff($profile['permissions'], $permissionIds->keys()->all()));
            if ($missingPermissions !== []) {
                throw new RuntimeException('Manager role profile is missing active permissions: '.implode(', ', $missingPermissions));
            }

            $role = Role::query()
                ->where('company_id', $companyId)
                ->where('code', $profile['code'])
                ->lockForUpdate()
                ->first();

            if ($role === null) {
                $role = Role::query()->create([
                    'company_id' => $companyId,
                    'name' => $profile['name'],
                    'code' => $profile['code'],
                    'status' => 'active',
                ]);
                $role->permissions()->sync($permissionIds->values()->all());
            } elseif ($role->status !== 'active') {
                throw ValidationException::withMessages([
                    'manager_type' => ['دور المدير القياسي غير نشط؛ فعّله قبل إسناده.'],
                ]);
            }
            $scopeType = DataScopeType::query()
                ->where('key', $profile['scope_type'])
                ->where('is_active', true)
                ->first();
            if ($scopeType === null) {
                throw new RuntimeException('Manager role profile scope is not configured: '.$profile['scope_type']);
            }

            $rolePermissions = RolePermission::query()
                ->where('role_id', $role->id)
                ->whereIn('permission_id', $permissionIds->values())
                ->get()
                ->keyBy('permission_id');

            foreach ($profile['scoped_permissions'] as $permissionKey) {
                $permissionId = $permissionIds->get($permissionKey);
                $rolePermission = $rolePermissions->get($permissionId);
                if ($rolePermission === null) {
                    continue;
                }

                RolePermissionScope::query()
                    ->where('role_permission_id', $rolePermission->id)
                    ->delete();

                RolePermissionScope::query()->create([
                    'role_permission_id' => $rolePermission->id,
                    'data_scope_type_id' => $scopeType->id,
                    'scope_target_id' => $scopeTargetId,
                ]);
            }

            if ($user->employee_id === null) {
                $user->employee_id = $employee->id;
                $user->save();
            }

            $systemRoleIds = Role::query()
                ->where('company_id', $companyId)
                ->where(function ($query): void {
                    $query->where('code', 'system-direct-manager')
                        ->orWhere('code', 'like', 'system-department-manager-%');
                })
                ->where('id', '!=', $role->id)
                ->pluck('id');
            $removedRoleIds = UserRole::query()
                ->where('user_id', $user->id)
                ->where('company_id', $companyId)
                ->whereIn('role_id', $systemRoleIds)
                ->pluck('role_id')
                ->all();
            UserRole::query()
                ->where('user_id', $user->id)
                ->where('company_id', $companyId)
                ->whereIn('role_id', $systemRoleIds)
                ->delete();

            UserRole::query()->firstOrCreate([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'company_id' => $companyId,
            ]);

            $this->audit->record(
                'identity.manager_profile.assigned',
                'user',
                (int) $user->id,
                $companyId,
                ['role_ids' => $removedRoleIds],
                [
                    'role_id' => (int) $role->id,
                    'employee_id' => (int) $employee->id,
                    'manager_type' => $managerType,
                    'scope_type' => $profile['scope_type'],
                    'scope_target_id' => $scopeTargetId,
                ],
            );

            return [
                'user_id' => (int) $user->id,
                'role_id' => (int) $role->id,
                'role_code' => $role->code,
                'manager_type' => $managerType,
                'employee_id' => (int) $employee->id,
                'scope_type' => $profile['scope_type'],
                'scope_target_id' => $scopeTargetId,
            ];
        });
    }
}
