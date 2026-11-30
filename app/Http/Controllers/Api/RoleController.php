<?php

namespace App\Http\Controllers\Api;

use App\Application\Services\Audit\AuditLogger;
use App\Application\Services\Identity\PlatformAdminGuard;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\StoreRoleRequest;
use App\Http\Requests\Identity\SyncRolePermissionsRequest;
use App\Http\Requests\Identity\UpdateRoleRequest;
use App\Http\Resources\RoleResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RoleController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Role::class);

        return RoleResource::collection(
            $company->roles()->with('permissions')->paginate()
        );
    }

    public function store(StoreRoleRequest $request, Company $company)
    {
        $this->authorize('create', Role::class);

        $role = $company->roles()->create($request->validated());

        return RoleResource::make($role)->response()->setStatusCode(201);
    }

    public function show(Company $company, Role $role)
    {
        $this->authorize('view', $role);

        return RoleResource::make($role->load('permissions'));
    }

    public function update(UpdateRoleRequest $request, Company $company, Role $role)
    {
        $this->authorize('update', $role);

        $role->update($request->validated());

        return RoleResource::make($role->fresh('permissions'));
    }

    public function destroy(Company $company, Role $role)
    {
        $this->authorize('delete', $role);

        $role->delete();

        return response()->json(null, 204);
    }

    /**
     * Platform-scoped roles (company_id null) live outside any company
     * route segment.
     */
    public function indexPlatform()
    {
        $this->authorize('viewAnyPlatform', Role::class);

        return RoleResource::collection(
            Role::withoutGlobalScopes()->whereNull('company_id')->with('permissions')->paginate()
        );
    }

    public function storePlatform(StoreRoleRequest $request)
    {
        $this->authorize('createPlatform', Role::class);

        $role = Role::query()->create([...$request->validated(), 'company_id' => null]);
        app(AuditLogger::class)->record(
            'platform.role.created',
            'role',
            (int) $role->id,
            null,
            null,
            $role->only(['name', 'code', 'status']),
        );

        return RoleResource::make($role)->response()->setStatusCode(201);
    }

    public function showPlatform(Role $role)
    {
        abort_unless($role->company_id === null, 404);
        $this->authorize('viewPlatform', $role);

        return RoleResource::make($role->load('permissions'));
    }

    public function updatePlatform(UpdateRoleRequest $request, Role $role)
    {
        abort_unless($role->company_id === null, 404);
        $this->authorize('updatePlatform', $role);
        $data = $request->validated();

        if (
            ($data['status'] ?? null) === 'inactive'
            && $role->status === 'active'
            && $role->permissions()->where('key', 'platform.identity.manage')->exists()
            && $role->users()->where('users.status', 'active')->whereNull('user_roles.company_id')->exists()
        ) {
            app(PlatformAdminGuard::class)->ensureAnotherActiveAdministrator(excludingRoleId: (int) $role->getKey());
        }

        $before = $role->only(['name', 'code', 'status']);
        $role->update($data);
        app(AuditLogger::class)->record(
            'platform.role.updated',
            'role',
            (int) $role->id,
            null,
            $before,
            $role->only(['name', 'code', 'status']),
        );

        return RoleResource::make($role->fresh('permissions'));
    }

    public function destroyPlatform(Role $role)
    {
        abort_unless($role->company_id === null, 404);
        $this->authorize('deletePlatform', $role);

        if ($role->users()->exists()) {
            throw ValidationException::withMessages([
                'role' => 'Remove this platform role from all users before deleting it.',
            ]);
        }

        app(AuditLogger::class)->record(
            'platform.role.deleted',
            'role',
            (int) $role->id,
            null,
            $role->only(['name', 'code', 'status']),
            null,
        );
        $role->delete();

        return response()->json(null, 204);
    }

    public function syncPlatformPermissions(
        SyncRolePermissionsRequest $request,
        Role $role
    ) {
        abort_unless($role->company_id === null, 404);
        $permissionIds = $request->validated()['permission_ids'];
        $permissionKeys = Permission::query()
            ->whereIn('id', $permissionIds)
            ->orderBy('key')
            ->pluck('key')
            ->all();
        $this->authorize('syncPlatformPermissions', [$role, $permissionKeys]);

        DB::transaction(function () use ($permissionIds, $permissionKeys, $role): void {
            $lockedRole = Role::query()
                ->whereNull('company_id')
                ->whereKey($role->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->authorize('syncPlatformPermissions', [$lockedRole, $permissionKeys]);

            $before = $lockedRole->permissions()->orderBy('key')->pluck('key')->all();
            $losesPlatformAdmin = in_array('platform.identity.manage', $before, true)
                && ! in_array('platform.identity.manage', $permissionKeys, true);
            $hasActiveAssignments = $lockedRole->users()
                ->where('users.status', 'active')
                ->whereNull('user_roles.company_id')
                ->exists();
            if ($losesPlatformAdmin && $hasActiveAssignments) {
                app(PlatformAdminGuard::class)->ensureAnotherActiveAdministrator(excludingRoleId: (int) $lockedRole->getKey());
            }

            $lockedRole->permissions()->sync($permissionIds);
            app(AuditLogger::class)->record(
                'platform.role.permissions_synced',
                'role',
                (int) $lockedRole->id,
                null,
                ['permissions' => $before],
                ['permissions' => $lockedRole->permissions()->orderBy('key')->pluck('key')->all()],
            );
        });

        return RoleResource::make($role->fresh('permissions'));
    }

    public function syncPermissions(
        SyncRolePermissionsRequest $request,
        Company $company,
        Role $role
    ) {
        $permissionIds = $request->validated()['permission_ids'];
        $this->authorize('syncPermissions', [
            $role,
            Permission::query()->whereIn('id', $permissionIds)->pluck('key')->all(),
        ]);

        DB::transaction(function () use ($company, $permissionIds, $role): void {
            $lockedRole = Role::query()
                ->where('company_id', $company->id)
                ->whereKey($role->id)
                ->lockForUpdate()
                ->firstOrFail();
            $directReportsPermission = Permission::query()
                ->where('key', Permission::DIRECT_REPORTS_SCOPE)
                ->first();
            $currentlyHasDirectReportsGrant = $lockedRole->permissions()
                ->where('permissions.key', Permission::DIRECT_REPORTS_SCOPE)
                ->exists();
            $requestedDirectReportsGrant = $directReportsPermission !== null
                && in_array((int) $directReportsPermission->id, array_map('intval', $permissionIds), true);

            if (
                $currentlyHasDirectReportsGrant
                && ! $requestedDirectReportsGrant
                && DB::table('user_roles')
                    ->where('role_id', $lockedRole->id)
                    ->where('company_id', $company->id)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'permission_ids' => 'Revoke this role from its users before removing its direct-reports scope permission.',
                ]);
            }

            $before = $lockedRole->permissions()->orderBy('key')->pluck('key')->all();
            $lockedRole->permissions()->sync($permissionIds);
            app(AuditLogger::class)->record(
                'identity.role.permissions_synced', 'role', $lockedRole->id, $lockedRole->company_id,
                ['permissions' => $before],
                ['permissions' => $lockedRole->permissions()->orderBy('key')->pluck('key')->all()],
            );
        });

        return RoleResource::make($role->fresh('permissions'));
    }

}
