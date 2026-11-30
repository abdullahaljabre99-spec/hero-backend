<?php

namespace App\Application\Actions\Platform;

use App\Application\Actions\Company\CreateCompanyAction;
use App\Application\Actions\Company\EnsureHrManagerRole;
use App\Application\Services\Audit\AuditLogger;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * F-12 — controlled company provisioning. One transaction creates the company (with its default
 * settings), a company-scoped HR manager role, and the first company administrator user linked to
 * that role. Either everything exists afterwards or nothing does. Callers must already have
 * authorized a platform administrator (`platform.companies.provision`).
 *
 * The first account is always a company-scoped HR manager. It receives every active company
 * permission, while platform permissions remain exclusive to platform-scoped roles.
 */
class ProvisionCompanyAction
{
    public function __construct(
        private readonly CreateCompanyAction $createCompany,
        private readonly EnsureHrManagerRole $ensureHrManagerRole,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, code: string}  $company
     * @param  array{name: string, email: string, password: string, phone: string, address: string}  $admin
     * @return array{company: Company, admin: User, role: Role}
     */
    public function execute(array $company, array $admin, ?int $actorUserId = null): array
    {
        return DB::transaction(function () use ($company, $admin, $actorUserId) {
            $created = $this->createCompany->execute(['name' => $company['name'], 'code' => $company['code'], 'status' => 'active']);

            $role = $this->ensureHrManagerRole->execute($created);

            $user = User::query()->create([
                'name' => $admin['name'],
                'email' => $admin['email'],
                'password' => Hash::make($admin['password']),
                'phone' => $admin['phone'],
                'address' => $admin['address'],
                'company_id' => $created->id,
                'status' => 'active',
            ]);
            $user->roles()->attach($role->id, ['company_id' => $created->id]);

            $this->audit->record('platform.company.provisioned', 'company', $created->id, $created->id, null, [
                'code' => $created->code, 'first_admin_user_id' => $user->id, 'role_id' => $role->id, 'actor_user_id' => $actorUserId,
            ]);

            return ['company' => $created, 'admin' => $user, 'role' => $role];
        });
    }
}
