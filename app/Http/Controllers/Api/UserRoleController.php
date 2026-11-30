<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Identity\AssignDirectManagerAction;
use App\Application\Services\Audit\AuditLogger;
use App\Application\Services\Identity\PlatformAdminGuard;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Models\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\AssignDirectManagerRequest;
use App\Http\Requests\Identity\AssignUserRoleRequest;
use App\Http\Resources\UserRoleResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserRoleController extends Controller
{
    public function index(Company $company, User $user)
    {
        $this->authorizeAssignment($user, null, $company->id);
        $this->assertTargetBelongsToCompany($user, $company->id);

        return UserRoleResource::collection(
            $user->roles()->wherePivot('company_id', $company->id)->get()
        );
    }

    public function store(AssignUserRoleRequest $request, Company $company, User $user)
    {
        $role = Role::query()->findOrFail($request->validated()['role_id']);
        $this->assertRoleIsActive($role);

        $this->authorizeAssignment($user, $role, $company->id);
        $this->assertTargetBelongsToCompany($user, $company->id);

        $user->roles()->syncWithoutDetaching([
            $role->id => ['company_id' => $company->id],
        ]);
        app(AuditLogger::class)->record('identity.user_role.assigned', 'user', $user->id, $company->id, null, ['role_id' => $role->id, 'scope' => 'company']);

        return UserRoleResource::collection($user->roles()->wherePivot('company_id', $company->id)->get())
            ->response()
            ->setStatusCode(201);
    }

    public function assignDirectManager(
        AssignDirectManagerRequest $request,
        Company $company,
        User $user,
        AssignDirectManagerAction $action
    ) {
        $data = $request->validated();
        $role = Role::query()
            ->where('company_id', $company->id)
            ->findOrFail($data['role_id']);

        $this->authorizeAssignment($user, $role, $company->id);
        $this->assertTargetBelongsToCompany($user, $company->id);

        $assignment = $action->execute(
            (int) $user->id,
            (int) $company->id,
            (int) $role->id,
            (int) $data['employee_id'],
        );

        return response()->json([
            'data' => $assignment + [
                'scope_type' => 'employees_under_manager',
                'scope_target_id' => null,
            ],
        ]);
    }

    public function destroy(Company $company, User $user, Role $role)
    {
        $this->authorizeAssignment($user, $role, $company->id);
        $this->assertTargetBelongsToCompany($user, $company->id);

        DB::transaction(function () use ($company, $role, $user): void {
            $assignment = UserRole::query()
                ->where('user_id', $user->id)
                ->where('role_id', $role->id)
                ->where('company_id', $company->id)
                ->lockForUpdate()
                ->first();

            if ($assignment !== null) {
                $assignment->delete();
                $isDirectManagerRole = $role->permissions()
                    ->where('permissions.key', Permission::DIRECT_REPORTS_SCOPE)
                    ->exists();
                app(AuditLogger::class)->record(
                    $isDirectManagerRole
                        ? 'identity.direct_manager_assignment.revoked'
                        : 'identity.user_role.revoked',
                    'user',
                    $user->id,
                    $company->id,
                    [
                        'role_id' => $role->id,
                        'employee_id' => $isDirectManagerRole ? $user->employee_id : null,
                        'scope_type' => $isDirectManagerRole ? 'employees_under_manager' : 'company',
                        'scope_target_id' => null,
                    ],
                    null,
                );
            }
        });

        return response()->json(null, 204);
    }

    public function storePlatform(AssignUserRoleRequest $request, User $user)
    {
        $role = Role::query()->findOrFail($request->validated()['role_id']);
        $this->assertRoleIsActive($role);

        $this->authorizeAssignment($user, $role, null);

        $user->roles()->syncWithoutDetaching([
            $role->id => ['company_id' => null],
        ]);
        app(AuditLogger::class)->record('identity.user_role.assigned', 'user', $user->id, null, null, ['role_id' => $role->id, 'scope' => 'platform']);

        return UserRoleResource::collection($user->roles()->wherePivotNull('company_id')->get())
            ->response()
            ->setStatusCode(201);
    }

    public function indexPlatform(User $user)
    {
        $this->authorize('view-platform-user-roles', $user);

        return UserRoleResource::collection(
            $user->roles()
                ->whereNull('roles.company_id')
                ->wherePivotNull('company_id')
                ->orderBy('roles.name')
                ->get()
        );
    }

    public function destroyPlatform(User $user, Role $role)
    {
        $this->authorizeAssignment($user, $role, null);

        DB::transaction(function () use ($user, $role): void {
            $assignment = UserRole::query()
                ->where('user_id', $user->id)
                ->where('role_id', $role->id)
                ->whereNull('company_id')
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                return;
            }

            $isActivePlatformAdminRole = $user->status === 'active'
                && $role->status === 'active'
                && $role->permissions()->where('key', 'platform.identity.manage')->exists();
            if ($isActivePlatformAdminRole) {
                $hasOtherAdminRole = $user->roles()
                    ->where('roles.status', 'active')
                    ->whereNull('roles.company_id')
                    ->where('roles.id', '<>', $role->getKey())
                    ->whereNull('user_roles.company_id')
                    ->whereHas('permissions', fn ($query) => $query->where('permissions.key', 'platform.identity.manage'))
                    ->exists();

                if (! $hasOtherAdminRole) {
                    app(PlatformAdminGuard::class)->ensureAnotherActiveAdministrator(excludingUserId: (int) $user->getKey());
                }
            }

            $assignment->delete();
            app(AuditLogger::class)->record(
                'identity.user_role.revoked',
                'user',
                (int) $user->id,
                null,
                ['role_id' => $role->id, 'scope' => 'platform'],
                null,
            );
        });

        return response()->json(null, 204);
    }

    /**
     * $user is the TARGET of the assignment; the policy receives the ACTOR implicitly (the Gate's
     * authenticated user) and the target explicitly, so the two can never be confused.
     */
    private function authorizeAssignment(User $user, ?Role $role, ?int $companyId): void
    {
        $role ??= new Role(['company_id' => $companyId]);

        $this->authorize('assign-user-role', [$role, $companyId, $user]);
    }

    private function assertRoleIsActive(Role $role): void
    {
        if ($role->status !== 'active') {
            throw ValidationException::withMessages([
                'role_id' => 'Only active roles may be assigned.',
            ]);
        }
    }

    /**
     * F-10: a company-scoped assignment is only valid for a user that belongs to that company.
     * Deliberate 404 (not a database error from the composite FK, which stays as defense in depth),
     * and it does not reveal whether the user exists in another company.
     */
    private function assertTargetBelongsToCompany(User $target, int $companyId): void
    {
        abort_unless((int) $target->company_id === $companyId, 404, 'User not found in this company.'); // defense in depth: UserRolePolicy already returns 403 first
    }
}
