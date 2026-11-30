<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\DataScopeType;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Application\Actions\Overtime\CreateOvertimeAssignmentAction;
use App\Application\Actions\Overtime\RejectOvertimeHoursAction;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function setOvertimePermissionBranchScope(User $user, Company $company, string $permission, int $branchId): void
{
    $roleId = DB::table('user_roles')
        ->where('user_id', $user->id)
        ->where('company_id', $company->id)
        ->value('role_id');
    $permissionId = DB::table('permissions')->where('key', $permission)->value('id');
    $rolePermissionId = DB::table('role_permissions')
        ->where('role_id', $roleId)
        ->where('permission_id', $permissionId)
        ->value('id');

    DB::table('role_permission_scopes')->where('role_permission_id', $rolePermissionId)->delete();
    $scopeType = DataScopeType::query()->firstOrCreate(
        ['key' => DataScopeType::BRANCH],
        ['label' => 'Branch', 'is_active' => true],
    );
    DB::table('role_permission_scopes')->insert([
        'role_permission_id' => $rolePermissionId,
        'data_scope_type_id' => $scopeType->id,
        'scope_target_id' => $branchId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('branch-scoped overtime access excludes other branches and employees without a branch', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, [
        'overtime.assignments.view',
        'overtime.assignments.approve',
    ]);
    $allowedBranch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    setOvertimePermissionBranchScope($actor, $company, 'overtime.assignments.view', $allowedBranch->id);
    setOvertimePermissionBranchScope($actor, $company, 'overtime.assignments.approve', $allowedBranch->id);

    $allowedEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $allowedBranch->id,
    ]);
    $otherEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $otherBranch->id,
    ]);
    $branchlessEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'branch_id' => null,
    ]);
    OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $allowedEmployee->id,
    ]);
    $otherAssignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $otherEmployee->id,
        'status' => 'pending_hr',
    ]);
    OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $branchlessEmployee->id,
    ]);

    $this->getJson("/api/companies/{$company->id}/overtime-assignments")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee_id', $allowedEmployee->id);

    $this->postJson("/api/companies/{$company->id}/overtime-assignments/{$otherAssignment->id}/approve")
        ->assertForbidden();
});

test('overtime access fails closed when permission scope metadata is absent', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ['overtime.assignments.view']);

    $roleId = DB::table('user_roles')
        ->where('user_id', $actor->id)
        ->where('company_id', $company->id)
        ->value('role_id');
    $permissionId = DB::table('permissions')->where('key', 'overtime.assignments.view')->value('id');
    $rolePermissionId = DB::table('role_permissions')
        ->where('role_id', $roleId)
        ->where('permission_id', $permissionId)
        ->value('id');
    DB::table('role_permission_scopes')->where('role_permission_id', $rolePermissionId)->delete();

    $this->getJson("/api/companies/{$company->id}/overtime-assignments")->assertForbidden();
});

test('direct assignment creation rechecks the current branch scope', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ['overtime.assignments.create']);
    $allowedBranch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    setOvertimePermissionBranchScope($actor, $company, 'overtime.assignments.create', $allowedBranch->id);
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $otherBranch->id,
    ]);

    expect(fn () => app(CreateOvertimeAssignmentAction::class)->execute(
        companyId: $company->id,
        employeeId: $employee->id,
        date: Carbon::parse('2026-11-13'),
        startTime: '18:00',
        endTime: '19:00',
        task: null,
        reason: null,
        notes: null,
        attachmentPath: null,
        actor: $actor,
    ))->toThrow(AuthorizationException::class);

    expect(OvertimeAssignment::forCompany($company->id)->where('employee_id', $employee->id)->exists())->toBeFalse();
});

test('direct hours rejection rechecks the current employee branch scope', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ['overtime.results.reject_hours']);
    $allowedBranch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    setOvertimePermissionBranchScope($actor, $company, 'overtime.results.reject_hours', $allowedBranch->id);
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $otherBranch->id,
    ]);
    $assignment = OvertimeAssignment::factory()->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
    ]);
    $result = OvertimeResult::factory()->pendingHoursApproval()->create([
        'company_id' => $company->id,
        'overtime_assignment_id' => $assignment->id,
        'employee_id' => $employee->id,
    ]);

    expect(fn () => app(RejectOvertimeHoursAction::class)->execute(
        $company->id,
        $result->id,
        $actor,
        'Rejected',
    ))->toThrow(AuthorizationException::class);

    expect($result->fresh()->status->value)->toBe('pending_hours_approval');
});
