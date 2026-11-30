<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Job;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use Laravel\Sanctum\Sanctum;

/** Shared by the Phase 12 lifecycle tests; loaded with require_once so helpers are defined exactly once. */
if (! function_exists('lcUser')) {
    /**
     * @param  array<int, string>  $permissions
     */
    function lcUser(Company $company, array $permissions, ?Employee $employee = null): User
    {
        $user = User::factory()->create(['company_id' => $company->id, 'employee_id' => $employee?->id]);
        Sanctum::actingAs($user, ['*']);

        foreach ($permissions as $permission) {
            lcGrantPermission($user, $company, $permission);
        }

        return $user;
    }

    function lcGrantPermission(User $user, Company $company, string $permission): void
    {
        grantPermission($user, $permission, $company->id);

        if (! str_starts_with($permission, 'promotions.') && ! str_starts_with($permission, 'transfers.')) {
            return;
        }

        $permissionId = (int) Permission::query()->where('key', $permission)->value('id');
        $role = $user->roles()
            ->whereHas('permissions', fn ($query) => $query->where('permissions.id', $permissionId))
            ->orderByDesc('roles.id')
            ->first();

        if ($role === null || $permissionId === 0) {
            throw new RuntimeException("Unable to resolve the lifecycle permission grant: {$permission}");
        }

        attachCompanyScopeToPermission($role, $permissionId);
    }

    function lcEmployee(Company $company, array $attributes = []): Employee
    {
        return Employee::factory()->create($attributes + [
            'company_id' => $company->id,
            'current_salary' => '1000.00',
            'salary_currency' => 'USD',
        ]);
    }

    function lcUrl(Company $company, string $path): string
    {
        return "/api/companies/{$company->id}/{$path}";
    }

    /** A CLOSED payroll period containing the employee (closed payroll = absolute lock). */
    function lcClosedPeriod(Company $company, Employee $employee, string $start = '2026-01-01', string $end = '2026-01-31', string $label = 'January 2026'): PayrollPeriod
    {
        $period = PayrollPeriod::factory()->closed()->create([
            'company_id' => $company->id,
            'period_label' => $label,
            'start_date' => $start,
            'end_date' => $end,
            'currency' => 'USD',
        ]);

        PayrollEmployeeRecord::factory()->calculated()->create([
            'company_id' => $company->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'currency' => 'USD',
            'base_salary_amount' => $employee->current_salary,
            'gross_amount' => $employee->current_salary,
            'net_amount' => $employee->current_salary,
        ]);

        return $period;
    }

    function lcSalaryPermissions(): array
    {
        return ['salary_changes.view', 'salary_changes.manage', 'salary_changes.approve', 'salary_changes.execute'];
    }
}

if (! function_exists('lcJob')) {
    function lcJob(Company $company, ?string $level = null): Job
    {
        return Job::factory()->create(['company_id' => $company->id, 'unit_id' => null, 'level' => $level]);
    }

    function lcPromotionPermissions(): array
    {
        return ['promotions.view', 'promotions.manage', 'promotions.approve', 'promotions.execute'];
    }

    function lcTransferPermissions(): array
    {
        return ['transfers.view', 'transfers.manage', 'transfers.approve', 'transfers.execute'];
    }
}
