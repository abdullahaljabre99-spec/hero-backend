<?php

namespace App\Http\Controllers\Api;

use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\SpaLoginRequest;
use App\Http\Requests\Identity\ChangePasswordRequest;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class SpaAuthController extends Controller
{
    public function login(SpaLoginRequest $request): JsonResponse
    {
        $guard = Auth::guard('identity');

        if (! $guard->attempt($request->safe()->only(['email', 'password']))) {
            throw new AuthenticationException('These credentials do not match our records.');
        }

        $user = $guard->user();

        if (! $user instanceof User) {
            $guard->logout();

            throw new AuthenticationException('These credentials do not match our records.');
        }

        if ($user->status !== 'active') {
            $guard->logout();

            throw new AuthenticationException('This account is inactive.');
        }

        $request->session()->regenerate();

        return response()->json([
            'user' => $this->userData($user),
        ]);
    }

    public function user(Request $request): JsonResponse
    {
        $user = $request->user('identity');

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return response()->json([
            'user' => $this->userData($user),
        ]);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('identity')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user('identity');

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $data = $request->validated();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'current_password' => ['كلمة المرور الحالية غير صحيحة.'],
            ]);
        }

        $user->forceFill(['password' => $data['password']])->save();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'تم تغيير كلمة المرور بنجاح.']);
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $user = $request->user('identity');

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $validated = $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
        }

        $path = $validated['avatar']->store('avatars', 'public');
        $user->forceFill(['avatar_path' => $path])->save();

        return response()->json([
            'avatar_url' => Storage::disk('public')->url($path),
        ]);
    }

    public function deleteAvatar(Request $request): JsonResponse
    {
        $user = $request->user('identity');

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }

        return response()->json(['avatar_url' => null]);
    }

    /**
     * @return array{
     *     id: int|string,
     *     name: string,
     *     email: string,
     *     company_id: int|string|null,
     *     employee_id: int|string|null,
     *     roles: list<string>,
     *     permissions: list<string>,
     *     avatar_url: string|null,
     *     data_scopes: list<array{permission: string, type: string, target_id: int|null}>
     * }
     */
    private function userData(User $user): array
    {
        return [
            'id' => $user->getAuthIdentifier(),
            'name' => $user->name,
            'email' => $user->email,
            'company_id' => $user->company_id,
            'employee_id' => $user->employee_id,
            'avatar_url' => $user->avatar_path
                ? Storage::disk('public')->url($user->avatar_path)
                : null,
            'roles' => $this->activeRoleCodes($user),
            'permissions' => $this->effectivePermissionGrants($user)
                ->distinct()
                ->orderBy('permissions.key')
                ->pluck('permissions.key')
                ->all(),
            'data_scopes' => $this->effectivePermissionScopes($user),
        ];
    }

    /**
     * @return list<array{permission: string, type: string, target_id: int|null}>
     */
    private function effectivePermissionScopes(User $user): array
    {
        return $this->effectivePermissionGrants($user)
            ->leftJoin('role_permission_scopes', 'role_permission_scopes.role_permission_id', '=', 'role_permissions.id')
            ->leftJoin('data_scope_types', 'data_scope_types.id', '=', 'role_permission_scopes.data_scope_type_id')
            ->select([
                'role_permissions.id as role_permission_id',
                'permissions.key as permission',
                'role_permission_scopes.id as scope_id',
                'data_scope_types.key as type',
                'data_scope_types.is_active as scope_active',
                'role_permission_scopes.scope_target_id as target_id',
            ])
            ->orderBy('role_permissions.id')
            ->orderBy('data_scope_types.key')
            ->get()
            ->groupBy('role_permission_id')
            ->flatMap(static function ($grantScopes): array {
                $first = $grantScopes->first();
                if ($grantScopes->count() === 1 && $first->scope_id === null) {
                    return [[
                        'permission' => $first->permission,
                        'type' => 'company',
                        'target_id' => null,
                    ]];
                }

                return $grantScopes->map(static fn (object $scope): array => [
                    'permission' => $scope->permission,
                    'type' => $scope->scope_active ? $scope->type : 'inactive',
                    'target_id' => $scope->target_id === null ? null : (int) $scope->target_id,
                ])->all();
            })
            ->unique(fn (array $scope): string => implode('|', [
                $scope['permission'],
                $scope['type'],
                $scope['target_id'] === null ? '' : (string) $scope['target_id'],
            ]))
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function activeRoleCodes(User $user): array
    {
        return $user->roles()
            ->where('roles.status', 'active')
            ->where(function ($query) use ($user): void {
                $query->where(function ($platformAssignment): void {
                    $platformAssignment
                        ->whereNull('roles.company_id')
                        ->whereNull('user_roles.company_id');
                });

                if ($user->company_id !== null) {
                    $query->orWhere(function ($companyAssignment) use ($user): void {
                        $companyAssignment
                            ->where('roles.company_id', $user->company_id)
                            ->where('user_roles.company_id', $user->company_id);
                    });
                }
            })
            ->orderBy('roles.code')
            ->pluck('roles.code')
            ->unique()
            ->values()
            ->all();
    }

    private function effectivePermissionGrants(User $user): Builder
    {
        $query = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.user_id', $user->getAuthIdentifier())
            ->where('roles.status', 'active')
            ->where('permissions.status', 'active')
            ->where(function (Builder $query) use ($user): void {
                $query->where(function (Builder $platformQuery): void {
                    $platformQuery
                        ->where('permissions.key', 'like', 'platform.%')
                        ->whereNull('roles.company_id')
                        ->whereNull('user_roles.company_id');
                });

                if ($user->company_id !== null) {
                    $query->orWhere(function (Builder $companyQuery) use ($user): void {
                        $companyQuery
                            ->where('permissions.key', 'not like', 'platform.%')
                            ->where(function (Builder $roleQuery) use ($user): void {
                                $roleQuery
                                    ->whereNull('roles.company_id')
                                    ->orWhere('roles.company_id', $user->company_id);
                            })
                            ->where('user_roles.company_id', $user->company_id);
                    });
                } else {
                    $query->orWhere(function (Builder $platformRoleQuery): void {
                        $platformRoleQuery
                            ->where('permissions.key', 'not like', 'platform.%')
                            ->whereNull('roles.company_id')
                            ->whereNull('user_roles.company_id');
                    });
                }
            });

        return $query;
    }
}
