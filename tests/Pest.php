<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\DataScopeType;
use App\Domain\Workflow\Approval\ApproverResolution;
use App\Domain\Workflow\Approval\ApproverResolver;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstanceStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit/Attendance');

pest()->extend(TestCase::class)
    ->in('Unit/Leave');

pest()->extend(TestCase::class)
    ->in('Unit/Overtime');

pest()->extend(TestCase::class)
    ->in('Unit/Payroll');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Creates a user and authenticates it as the current Sanctum actor for the
 * rest of the test. Shared here (declared exactly once) because Pest test
 * files are all loaded into the same process — a global function
 * redeclared in two test files would fatal-error.
 */
/**
 * Make a user a member of a company (the normal case for company routes since Phase 16:
 * company routes require membership of the route's company or platform authorization).
 */
function joinCompany(User $user, Company $company): User
{
    $user->forceFill(['company_id' => $company->id])->save();

    return $user;
}

function actingUser(): User
{
    $user = User::factory()->create();

    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Grants a user a given permission key, optionally scoped to a company,
 * by creating a throwaway role + permission and attaching it. Used across
 * Identity & Access tests to avoid re-deriving role/permission plumbing in
 * every test file.
 */
function grantPermission(User $user, string $permissionKey, ?int $companyId = null): void
{
    $permission = Permission::query()->firstOrCreate(
        ['key' => $permissionKey],
        ['label' => $permissionKey, 'status' => 'active'],
    );

    $role = Role::query()->create([
        'company_id' => $companyId,
        'name' => 'Test Role '.$permissionKey,
        'code' => 'TEST-'.strtoupper(str()->random(8)),
        'status' => 'active',
    ]);

    $role->permissions()->attach($permission->id);

    $user->roles()->attach($role->id, ['company_id' => $companyId]);

    if ($companyId !== null && (str_starts_with($permissionKey, 'employees.') || str_starts_with($permissionKey, 'attendance.'))) {
        attachCompanyScopeToPermission($role, $permission->id);
    }
}

function attachCompanyScopeToPermission(Role $role, int $permissionId): void
{
    $rolePermissionId = DB::table('role_permissions')
        ->where('role_id', $role->id)
        ->where('permission_id', $permissionId)
        ->value('id');
    $scopeType = DataScopeType::query()->firstOrCreate(
        ['key' => DataScopeType::COMPANY],
        ['label' => 'Company'],
    );

    DB::table('role_permission_scopes')->insert([
        'role_permission_id' => $rolePermissionId,
        'data_scope_type_id' => $scopeType->id,
        'scope_target_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function grantPlatformAdmin(User $user): void
{
    grantPermission($user, 'platform.identity.manage', null);
}

/**
 * Builds a WorkflowDefinition with one condition set and the given ordered
 * steps, for Phase 4 workflow tests.
 *
 * @param  list<array{name: string, approver_strategy_type?: string, is_final_approval?: bool}>  $steps
 */
function createWorkflowDefinitionWithSteps(Company $company, array $steps): WorkflowDefinition
{
    $definition = WorkflowDefinition::factory()->create(['company_id' => $company->id]);

    $conditionSet = $definition->conditionSets()->create([
        'name' => 'Default',
        'priority' => 0,
        'conditions' => null,
        'is_default' => true,
        'status' => 'active',
    ]);

    foreach ($steps as $index => $step) {
        $conditionSet->steps()->create([
            'step_order' => $index + 1,
            'name' => $step['name'],
            'approver_strategy_type' => $step['approver_strategy_type'] ?? 'direct_manager',
            'approver_strategy_config' => null,
            'is_final_approval' => $step['is_final_approval'] ?? false,
        ]);
    }

    return $definition->fresh('conditionSets.steps');
}

/**
 * A minimal valid two-step workflow definition payload, for
 * WorkflowDefinitionController Store tests.
 */
function validDefinitionPayload(): array
{
    return [
        'operation_type' => 'leave_request',
        'name' => 'Standard Leave Approval',
        'condition_sets' => [
            [
                'name' => 'Default',
                'is_default' => true,
                'steps' => [
                    ['step_order' => 1, 'name' => 'Direct Manager', 'approver_strategy_type' => 'direct_manager'],
                    ['step_order' => 2, 'name' => 'HR', 'approver_strategy_type' => 'hr', 'is_final_approval' => true],
                ],
            ],
        ],
    ];
}
/**
 * Grants attendance and shift permissions to a test user
 * within the specified company.
 */
function grantAttendanceAccess(
    User $user,
    Company $company
): void {
    $permissions = [
        'attendance.view',
        'attendance.movements.create',
        'attendance.devices.view',
        'attendance.devices.manage',
        'attendance.results.calculate',
        'attendance.exceptions.resolve',
        'attendance.corrections.manage',
        'attendance.corrections.approve',
        'attendance.corrections.apply',
        'shifts.view',
        'shifts.manage',
        'shifts.assignments.manage',
    ];

    foreach ($permissions as $permission) {
        grantPermission(
            $user,
            $permission,
            $company->id
        );
    }
}
/**
 * Makes the workflow resolve each step to the specified test user.
 */
function useResolvedApprover(User $user): void
{
    app()->bind(
        ApproverResolver::class,
        fn () => new class($user->id) implements ApproverResolver
        {
            public function __construct(
                private int $userId
            ) {}

            public function resolve(
                WorkflowInstanceStep $step
            ): ApproverResolution {
                return ApproverResolution::resolved(
                    $this->userId
                );
            }
        }
    );
}

/**
 * Grants several permission keys to a user inside one company through a single throwaway role.
 *
 * @param  list<string>  $keys
 */
function grantPermissions(User $user, Company $company, array $keys): void
{
    $role = Role::query()->create([
        'company_id' => $company->id,
        'name' => 'Test Role',
        'code' => 'TEST-'.strtoupper(str()->random(8)),
        'status' => 'active',
    ]);

    foreach ($keys as $key) {
        $permission = Permission::query()->firstOrCreate(['key' => $key], ['label' => $key, 'status' => 'active']);
        $role->permissions()->attach($permission->id);
        if (str_starts_with($key, 'employees.') || str_starts_with($key, 'overtime.')) {
            attachCompanyScopeToPermission($role, $permission->id);
        }
    }

    $user->roles()->attach($role->id, ['company_id' => $company->id]);
}

/** joinCompany + explicit permissions (company membership alone grants no operation). */
function joinCompanyWith(User $user, Company $company, array $keys): User
{
    // A user belongs to one company at a time; drop role links of the company being left so the
    // composite (company_id, user_id) foreign key on user_roles stays satisfied.
    $user->roles()->detach();
    joinCompany($user, $company);
    grantPermissions($user, $company, $keys);

    return $user;
}

const ORG_PERMS = ['organization.view', 'organization.create', 'organization.update', 'organization.delete'];
const EMPLOYEE_PERMS = ['employees.view', 'employees.create', 'employees.update', 'employees.transfer', 'employees.organization_history.view'];
const OVERTIME_PERMS = [
    'overtime.rules.view', 'overtime.rules.manage', 'overtime.assignments.view', 'overtime.assignments.create',
    'overtime.assignments.submit', 'overtime.assignments.approve', 'overtime.assignments.reject',
    'overtime.assignments.return', 'overtime.assignments.cancel', 'overtime.results.view',
    'overtime.results.calculate', 'overtime.results.approve_hours', 'overtime.results.reject_hours',
];

/**
 * Leave requests are workflow-required (config/workflow_enforcement.php): a company with no active
 * `leave_request` definition cannot submit or decide leave. Tests that exercise leave business
 * effects, rather than the approval chain itself, call this to give the company a minimal
 * single-step final-approval definition resolved to the employee's direct manager.
 */
function defineLeaveWorkflow(Company $company, string $strategy = 'direct_manager'): WorkflowDefinition
{
    $existing = WorkflowDefinition::query()
        ->where('company_id', $company->id)->where('operation_type', 'leave_request')->where('status', 'active')->first();
    if ($existing !== null) {
        return $existing;
    }

    $definition = createWorkflowDefinitionWithSteps($company, [
        ['name' => 'Approval', 'approver_strategy_type' => $strategy, 'is_final_approval' => true],
    ]);
    $definition->update(['operation_type' => 'leave_request']);

    return $definition;
}

/** A real user of the company to act as the submitter of a leave request (the workflow engine needs an actor). */
function leaveSubmitterId(Company $company): int
{
    return User::factory()->create(['company_id' => $company->id])->id;
}
