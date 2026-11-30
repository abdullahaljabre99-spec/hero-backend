<?php

namespace App\Http\Controllers\Api\Platform;

use App\Application\Services\Audit\AuditLogger;
use App\Application\Services\Identity\PlatformAdminGuard;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\StorePlatformUserRequest;
use App\Http\Requests\Platform\UpdatePlatformUserRequest;
use App\Http\Resources\PlatformUserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlatformUserController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizePlatformIdentity($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'account_scope' => ['sometimes', Rule::in(['platform', 'company'])],
            'company_id' => ['sometimes', 'integer', 'min:1', 'exists:companies,id'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return PlatformUserResource::collection(
            User::query()->with('company:id,name,code')
                ->when(isset($filters['search']), function ($query) use ($filters): void {
                    $search = '%'.$filters['search'].'%';
                    $query->where(function ($query) use ($search): void {
                        $query->where('name', 'like', $search)
                            ->orWhere('email', 'like', $search);
                    });
                })
                ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
                ->when(($filters['account_scope'] ?? null) === 'platform', fn ($query) => $query->whereNull('company_id'))
                ->when(($filters['account_scope'] ?? null) === 'company', fn ($query) => $query->whereNotNull('company_id'))
                ->when(isset($filters['company_id']), fn ($query) => $query->where('company_id', $filters['company_id']))
                ->orderBy('name')
                ->orderBy('id')
                ->paginate($filters['per_page'] ?? 25)
                ->withQueryString()
        );
    }

    public function store(StorePlatformUserRequest $request)
    {
        $data = $request->validated();
        $user = DB::transaction(function () use ($data, $request): User {
            $user = User::query()->create($data + ['status' => 'active']);
            app(AuditLogger::class)->record(
                'platform.user.created',
                'user',
                (int) $user->id,
                $user->company_id === null ? null : (int) $user->company_id,
                null,
                $user->only(['name', 'email', 'company_id', 'status']),
            );

            return $user;
        });

        return PlatformUserResource::make($user->load('company:id,name,code'))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, User $user)
    {
        $this->authorizePlatformIdentity($request);

        return PlatformUserResource::make($user->load('company:id,name,code'));
    }

    public function update(UpdatePlatformUserRequest $request, User $user)
    {
        $actor = $this->authorizePlatformIdentity($request);
        $data = $request->validated();

        abort_if(
            (int) $actor->getAuthIdentifier() === (int) $user->getKey()
                && ($data['status'] ?? null) === 'inactive',
            422,
            'You cannot deactivate your own account.',
        );
        if (
            ($data['status'] ?? null) === 'inactive'
            && $user->status === 'active'
            && $user->hasPermission('platform.identity.manage')
        ) {
            app(PlatformAdminGuard::class)->ensureAnotherActiveAdministrator(
                excludingUserId: (int) $user->getKey(),
                errorField: 'user',
            );
        }

        $before = $user->only(['name', 'email', 'company_id', 'status']);
        $user->fill($data);
        $user->save();

        $after = $user->only(['name', 'email', 'company_id', 'status']);
        if (array_key_exists('password', $data)) {
            $after['password_changed'] = true;
        }

        app(AuditLogger::class)->record(
            'platform.user.updated',
            'user',
            (int) $user->id,
            $user->company_id === null ? null : (int) $user->company_id,
            $before,
            $after,
        );

        return PlatformUserResource::make($user->fresh('company:id,name,code'));
    }

    public function destroy(Request $request, User $user)
    {
        $actor = $this->authorizePlatformIdentity($request);

        abort_if((int) $actor->getAuthIdentifier() === (int) $user->getKey(), 422, 'You cannot delete your own account.');
        abort_if($user->status !== 'inactive', 422, 'Deactivate the account before deleting it.');

        if ($user->hasPermission('platform.identity.manage')) {
            app(PlatformAdminGuard::class)->ensureAnotherActiveAdministrator(
                excludingUserId: (int) $user->getKey(),
                errorField: 'user',
            );
        }

        DB::transaction(function () use ($user): void {
            app(AuditLogger::class)->record(
                'platform.user.deleted',
                'user',
                (int) $user->getKey(),
                $user->company_id === null ? null : (int) $user->company_id,
                $user->only(['name', 'email', 'company_id', 'status']),
                null,
            );

            $user->roles()->detach();
            $user->tokens()->delete();
            $user->delete();
        });

        return response()->noContent();
    }

    private function authorizePlatformIdentity(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasPermission('platform.identity.manage'), 403);

        return $user;
    }
}
