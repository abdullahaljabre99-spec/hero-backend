<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Lifecycle\Models\LifecycleSetting;
use App\Domain\Lifecycle\Models\ProbationRecord;
use App\Domain\Notification\Models\UserNotification;
use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function hrUser(Company $company, array $permissions)
{
    $user = User::factory()->create(['company_id' => $company->id]);
    foreach ($permissions as $p) {
        grantPermission($user, $p, $company->id);
    }

    return $user;
}

test('probation, contract and document reminders go to HR inside the company window and are not repeated', function () {
    $company = Company::factory()->create();
    LifecycleSetting::create(['company_id' => $company->id, 'contract_expiry_warning_days' => 30, 'document_expiry_warning_days' => 30, 'probation_warning_days' => 15]);
    $employee = Employee::factory()->for($company)->create(['first_name' => 'Sara', 'last_name' => 'Ali', 'employee_number' => 'E7']);
    $hr = hrUser($company, ['contracts.manage', 'employee_documents.manage', 'probation.manage']);
    $outsider = hrUser($company, []);

    Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'active', 'end_date' => now()->addDays(10)->toDateString()]);
    Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'active', 'end_date' => now()->addDays(90)->toDateString()]);
    EmployeeDocument::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'active', 'expiry_date' => now()->addDays(5)->toDateString()]);
    ProbationRecord::create(['company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => now()->subDays(80)->toDateString(), 'planned_end_date' => now()->addDays(10)->toDateString(), 'status' => 'active']);

    $this->artisan('lifecycle:send-expiry-reminders')->assertSuccessful();
    $this->artisan('lifecycle:send-expiry-reminders')->assertSuccessful();

    $types = UserNotification::where('recipient_user_id', $hr->id)->pluck('event_type')->sort()->values()->all();
    expect($types)->toBe(['contract.expiry_approaching', 'document.expiry_approaching', 'probation.ending'])
        ->and(UserNotification::where('recipient_user_id', $outsider->id)->count())->toBe(0);
});

test('a company without a configured warning window gets no reminder and other companies are unaffected', function () {
    $off = Company::factory()->create();
    $on = Company::factory()->create();
    LifecycleSetting::create(['company_id' => $on->id, 'contract_expiry_warning_days' => 30]);
    $hrOff = hrUser($off, ['contracts.manage']);
    $hrOn = hrUser($on, ['contracts.manage']);

    foreach ([$off, $on] as $company) {
        $employee = Employee::factory()->for($company)->create();
        Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'active', 'end_date' => now()->addDays(3)->toDateString()]);
    }

    $this->artisan('lifecycle:send-expiry-reminders')->assertSuccessful();

    expect(UserNotification::where('recipient_user_id', $hrOff->id)->count())->toBe(0)
        ->and(UserNotification::where('recipient_user_id', $hrOn->id)->count())->toBe(1)
        ->and(UserNotification::where('recipient_user_id', $hrOn->id)->first()->company_id)->toBe($on->id);
});

test('probation reminders respect a direct manager current employee scope', function () {
    $company = Company::factory()->create();
    LifecycleSetting::create(['company_id' => $company->id, 'probation_warning_days' => 15]);
    $manager = Employee::factory()->for($company)->create();
    $direct = Employee::factory()->for($company)->create(['manager_id' => $manager->id]);
    $peer = Employee::factory()->for($company)->create();
    $former = Employee::factory()->for($company)->create([
        'manager_id' => $manager->id,
        'status' => 'terminated',
        'termination_date' => now()->subDay()->toDateString(),
    ]);
    $user = hrUser($company, ['probation.manage']);
    $user->forceFill(['employee_id' => $manager->id])->save();
    grantPermission($user, Permission::DIRECT_REPORTS_SCOPE, $company->id);

    $directScopePermissionId = (int) Permission::query()
        ->where('key', Permission::DIRECT_REPORTS_SCOPE)
        ->value('id');
    $directScopeRole = $user->roles()
        ->whereHas('permissions', fn ($query) => $query->where('permissions.id', $directScopePermissionId))
        ->firstOrFail();
    $rolePermissionId = DB::table('role_permissions')
        ->where('role_id', $directScopeRole->id)
        ->where('permission_id', $directScopePermissionId)
        ->value('id');
    $managerScopeType = DataScopeType::query()->firstOrCreate(
        ['key' => DataScopeType::EMPLOYEES_UNDER_MANAGER],
        ['label' => 'Employees under manager'],
    );
    DB::table('role_permission_scopes')
        ->where('role_permission_id', $rolePermissionId)
        ->update([
            'data_scope_type_id' => $managerScopeType->id,
            'scope_target_id' => $manager->id,
            'updated_at' => now(),
        ]);

    foreach ([$direct, $peer, $former] as $employee) {
        ProbationRecord::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'start_date' => now()->subDays(80)->toDateString(),
            'planned_end_date' => now()->addDays(10)->toDateString(),
            'status' => 'active',
        ]);
    }

    $this->artisan('lifecycle:send-expiry-reminders')->assertSuccessful();

    $reminders = UserNotification::where('recipient_user_id', $user->id)
        ->where('event_type', 'probation.ending')
        ->get();
    expect($reminders)->toHaveCount(1)
        ->and((int) $reminders->first()->source_id)->toBe(
            (int) ProbationRecord::where('employee_id', $direct->id)->value('id'),
        );
});

test('replaced or expired contracts and documents are not reminded about', function () {
    $company = Company::factory()->create();
    LifecycleSetting::create(['company_id' => $company->id, 'contract_expiry_warning_days' => 30, 'document_expiry_warning_days' => 30]);
    $employee = Employee::factory()->for($company)->create();
    $hr = hrUser($company, ['contracts.manage', 'employee_documents.manage']);

    Contract::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'replaced', 'end_date' => now()->addDays(3)->toDateString()]);
    EmployeeDocument::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'replaced', 'expiry_date' => now()->addDays(3)->toDateString()]);

    $this->artisan('lifecycle:send-expiry-reminders')->assertSuccessful();

    expect(UserNotification::where('recipient_user_id', $hr->id)->count())->toBe(0);
});

test('the daily reminder command is registered with the scheduler', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);

    expect($commands->contains(fn ($c) => str_contains($c, 'lifecycle:send-expiry-reminders')))->toBeTrue();
});
