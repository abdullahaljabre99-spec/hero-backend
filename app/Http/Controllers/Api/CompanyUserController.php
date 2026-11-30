<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Identity\AssignCompanyManagerRoleAction;
use App\Application\Actions\Identity\InviteCompanyUserAction;
use App\Application\Actions\Identity\IssueCompanyUserInvitation;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\AssignCompanyManagerRoleRequest;
use App\Http\Requests\Identity\StoreCompanyUserInvitationRequest;
use App\Http\Resources\CompanyUserResource;
use Illuminate\Http\Request;

class CompanyUserController extends Controller
{
    public function managerProfiles(Request $request, Company $company)
    {
        $this->authorizeCompanyIdentity($request->user(), $company, 'identity.managers.assign');

        $profiles = collect(config('company_manager_roles'))->map(function (array $profile, string $managerType): array {
            $permissions = Permission::query()
                ->whereIn('key', $profile['permissions'])
                ->where('status', 'active')
                ->get(['key', 'label'])
                ->keyBy('key');
            $missingPermissions = array_values(array_diff($profile['permissions'], $permissions->keys()->all()));

            if ($missingPermissions !== []) {
                throw new \RuntimeException(
                    'Manager role profile is missing active permissions: '.implode(', ', $missingPermissions)
                );
            }

            return [
                'manager_type' => $managerType,
                'name' => $profile['name'],
                'scope_type' => $profile['scope_type'],
                'permissions' => array_map(
                    fn (string $key): array => [
                        'key' => $key,
                        'label' => $permissions->get($key)->label,
                    ],
                    $profile['permissions'],
                ),
            ];
        })->values();

        return response()->json(['data' => $profiles]);
    }

    public function index(Request $request, Company $company)
    {
        $this->authorizeCompanyIdentity($request->user(), $company, 'identity.users.view');

        return CompanyUserResource::collection(
            User::query()
                ->where('company_id', $company->id)
                ->with([
                    'employee.department',
                    'invitations' => fn ($query) => $query->orderByDesc('id'),
                    'roles' => fn ($query) => $query->wherePivot('company_id', $company->id),
                ])
                ->orderBy('name')
                ->paginate(min(max($request->integer('per_page', 25), 1), 100))
        );
    }

    public function invite(
        StoreCompanyUserInvitationRequest $request,
        Company $company,
        InviteCompanyUserAction $action
    ) {
        $this->authorizeCompanyIdentity($request->user(), $company, 'identity.users.invite');

        $result = $action->execute($company, $request->validated(), $request->user());

        return response()->json([
            'data' => CompanyUserResource::make($result['user'])->resolve($request),
            'delivery_status' => $result['delivery_status'],
        ], 201);
    }

    public function resendInvitation(
        Request $request,
        Company $company,
        User $user,
        IssueCompanyUserInvitation $issueInvitation
    ) {
        $this->authorizeCompanyIdentity($request->user(), $company, 'identity.users.invite');
        abort_unless((int) $user->company_id === (int) $company->id, 404);

        if ($user->status !== 'inactive' || $user->invitations()->whereNotNull('accepted_at')->exists()) {
            abort(409, 'لا يمكن إعادة إرسال دعوة لهذا الحساب.');
        }

        $result = $issueInvitation->execute($user, (int) $request->user()->id);

        return response()->json([
            'data' => CompanyUserResource::make($user->fresh([
                'employee.department',
                'invitations' => fn ($query) => $query->orderByDesc('id'),
                'roles' => fn ($query) => $query->wherePivot('company_id', $company->id),
            ]))->resolve($request),
            'delivery_status' => $result['delivery_status'],
        ]);
    }

    public function assignManagerProfile(
        AssignCompanyManagerRoleRequest $request,
        Company $company,
        User $user,
        AssignCompanyManagerRoleAction $action
    ) {
        $this->authorizeCompanyIdentity($request->user(), $company, 'identity.managers.assign');
        abort_unless((int) $user->company_id === (int) $company->id, 404);

        $assignment = $action->execute(
            $user,
            (int) $company->id,
            (int) $request->validated('employee_id'),
            $request->validated('manager_type'),
            $request->user(),
        );

        return response()->json(['data' => $assignment]);
    }

    private function authorizeCompanyIdentity(User $actor, Company $company, string $permission): void
    {
        abort_unless(
            $actor->hasPermission('platform.identity.manage')
                || ((int) $actor->company_id === (int) $company->id
                    && $actor->hasPermission($permission, (int) $company->id)),
            403,
        );
    }
}
