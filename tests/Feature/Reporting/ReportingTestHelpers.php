<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

if (! defined('RP_Q')) {
    define('RP_Q', 'from=2026-03-01&to=2026-03-31');
}

/** Shared by the Phase 15 tests; loaded with require_once so helpers are defined exactly once. */
if (! function_exists('rpUrl')) {
    function rpUrl(Company $company, string $path): string
    {
        return "/api/companies/{$company->id}/{$path}";
    }

    /**
     * A user with the given permissions. A bare key creates an explicit company
     * scope; key => list of [scopeKey, targetId|null] rows creates the listed
     * scopes (ADR-5). An empty list represents a permission with no scope row.
     *
     * @param  array<int|string, string|array<int, array{0: string, 1: ?int}>>  $grants
     */
    function rpUser(Company $company, array $grants, ?Employee $employee = null): User
    {
        $user = User::factory()->create(['company_id' => $company->id, 'employee_id' => $employee?->id]);
        Sanctum::actingAs($user, ['*']);

        foreach ($grants as $key => $value) {
            [$permissionKey, $scopes] = is_int($key)
                ? [$value, [[DataScopeType::COMPANY, null]]]
                : [$key, $value];

            $permission = Permission::query()->firstOrCreate(['key' => $permissionKey], ['label' => $permissionKey, 'status' => 'active']);
            $role = Role::query()->create([
                'company_id' => $company->id, 'name' => 'Role '.$permissionKey,
                'code' => 'RP-'.strtoupper(str()->random(8)), 'status' => 'active',
            ]);
            $role->permissions()->attach($permission->id);
            $user->roles()->attach($role->id, ['company_id' => $company->id]);

            $rpId = DB::table('role_permissions')->where('role_id', $role->id)->where('permission_id', $permission->id)->value('id');
            foreach ($scopes as [$scopeKey, $target]) {
                $type = DataScopeType::query()->firstOrCreate(['key' => $scopeKey], ['label' => $scopeKey]);
                DB::table('role_permission_scopes')->insert([
                    'role_permission_id' => $rpId, 'data_scope_type_id' => $type->id,
                    'scope_target_id' => $target, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return $user;
    }

    function rpEmployee(Company $company, array $attributes = []): Employee
    {
        return Employee::factory()->create($attributes + ['company_id' => $company->id, 'hire_date' => '2020-01-01']);
    }

    function rpBranch(Company $company): Branch
    {
        return Branch::factory()->create(['company_id' => $company->id]);
    }

    /** Records an organization change effective on $date (and sets the current snapshot to the new state). */
    function rpMoveBranch(Employee $employee, ?int $fromBranch, int $toBranch, string $date): void
    {
        EmployeeOrganizationHistory::query()->create([
            'company_id' => $employee->company_id, 'employee_id' => $employee->id,
            'previous_branch_id' => $fromBranch, 'new_branch_id' => $toBranch,
            'effective_date' => $date, 'reason' => 'test',
        ]);
        $employee->forceFill(['branch_id' => $toBranch])->save();
    }
}
