<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Reporting\Reporting;
use App\Domain\Reporting\Services\ReportRegistry;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Organization\Models\DataScopeType;
use App\Policies\ReportingPolicy;
use App\Providers\ReportingServiceProvider;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;

require_once __DIR__.'/ReportingTestHelpers.php';

uses(RefreshDatabase::class);

test('the reporting provider is registered and wires the policy and singletons', function () {
    expect(array_keys(app()->getLoadedProviders()))->toContain(ReportingServiceProvider::class)
        ->and(Gate::getPolicyFor(Reporting::class))->toBeInstanceOf(ReportingPolicy::class)
        ->and(app(ReportRegistry::class))->toBe(app(ReportRegistry::class));
});

test('policy abilities require the matching permission in the route company', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $registry = app(ReportRegistry::class);
    $attendance = $registry->find('attendance');
    $payroll = $registry->find('payroll');

    $user = rpUser($a, ['reports.view', 'dashboard.view', 'attendance.view']);
    expect($user->can('viewAnyReport', [Reporting::class, $a]))->toBeTrue()
        ->and($user->can('viewReport', [Reporting::class, $a, $attendance]))->toBeTrue()
        ->and($user->can('viewReport', [Reporting::class, $a, $payroll]))->toBeFalse()
        ->and($user->can('exportReport', [Reporting::class, $a, $attendance]))->toBeFalse()
        ->and($user->can('viewDashboard', [Reporting::class, $a]))->toBeTrue()
        ->and($user->can('search', [Reporting::class, $a]))->toBeFalse()
        // a member of company A is refused in company B even with the same permissions
        ->and($user->can('viewAnyReport', [Reporting::class, $b]))->toBeFalse();

    $reportsOnly = rpUser($a, ['reports.view']);
    $domainOnly = rpUser($a, ['attendance.view']);
    expect($reportsOnly->can('viewReport', [Reporting::class, $a, $attendance]))->toBeFalse()
        ->and($domainOnly->can('viewReport', [Reporting::class, $a, $attendance]))->toBeFalse();

    $exporter = rpUser($a, ['reports.view', 'reports.export', 'payroll.view', 'search.use']);
    expect($exporter->can('exportReport', [Reporting::class, $a, $payroll]))->toBeTrue()
        ->and($exporter->can('search', [Reporting::class, $a]))->toBeTrue();
});

test('reporting scopes ignore permissions from inactive roles', function () {
    $company = Company::factory()->create();
    $user = rpUser($company, ['reports.view']);
    $user->roles()->firstOrFail()->update(['status' => 'inactive']);

    $scope = app(ReportAccess::class)->scopeFor($user, $company->id, 'reports.view');

    expect($user->hasPermission('reports.view', $company->id))->toBeFalse()
        ->and($scope->isEmpty())->toBeTrue()
        ->and($scope->companyWide)->toBeFalse();
});

test('scope-bound permissions without valid explicit scopes fail closed', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $employee = rpEmployee($company);
    $foreignBranch = rpBranch($otherCompany);
    $user = rpUser($company, [
        'employees.view' => [],
        'reports.view' => [],
        'dashboard.view' => [],
        'search.use' => [],
        'employees.update' => [['branch', $foreignBranch->id]],
    ], $employee);
    $access = app(ReportAccess::class);

    $this->getJson(rpUrl($company, 'employees'))->assertStatus(403);
    $this->patchJson(rpUrl($company, "employees/{$employee->id}"), ['first_name' => 'Changed'])
        ->assertStatus(403);

    $employeeScope = $access->scopeFor($user, $company->id, 'employees.view');
    $missingPermissionScope = $access->scopeFor($user, $company->id, 'employees.transfer');

    expect($employeeScope->companyWide)->toBeFalse()
        ->and($employeeScope->isEmpty())->toBeTrue()
        ->and($missingPermissionScope->companyWide)->toBeFalse()
        ->and($access->hasScope($user, $company->id, 'employees.view'))->toBeFalse()
        ->and($access->hasScope($user, $company->id, 'employees.update'))->toBeFalse()
        ->and($access->canSeeEmployee($user, $company->id, 'employees.view', $employee->id))->toBeFalse()
        ->and($user->can('viewAnyReport', [Reporting::class, $company]))->toBeFalse()
        ->and($user->can('viewDashboard', [Reporting::class, $company]))->toBeFalse()
        ->and($user->can('search', [Reporting::class, $company]))->toBeFalse();

    $unsupportedScopeUser = rpUser($company, ['reports.view' => [['team', null]]]);
    expect($access->scopeFor($unsupportedScopeUser, $company->id, 'reports.view')->companyWide)->toBeFalse()
        ->and($access->hasScope($unsupportedScopeUser, $company->id, 'reports.view'))->toBeFalse();

    expect(fn () => $access->requireScopeForPermissions($user, $company->id, ['reports.view']))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $access->requireScopeForPermissions($unsupportedScopeUser, $company->id, ['reports.view']))
        ->toThrow(AuthorizationException::class);
});

test('inactive company-wide report grants do not widen an active scoped grant', function () {
    $company = Company::factory()->create();
    $branch = rpBranch($company);
    $user = rpUser($company, [
        'reports.view' => [[DataScopeType::BRANCH, $branch->id]],
    ]);

    $permission = Permission::query()->where('key', 'reports.view')->firstOrFail();
    $inactiveRole = Role::factory()->create([
        'company_id' => $company->id,
        'status' => 'inactive',
    ]);
    $inactiveRole->permissions()->attach($permission->id);
    $user->roles()->attach($inactiveRole->id, ['company_id' => $company->id]);

    $scope = app(ReportAccess::class)->scopeFor($user, $company->id, 'reports.view');

    expect($user->hasPermission('reports.view', $company->id))->toBeTrue()
        ->and($scope->companyWide)->toBeFalse()
        ->and($scope->branchIds)->toBe([$branch->id])
        ->and($scope->departmentIds)->toBeEmpty()
        ->and($scope->sectionIds)->toBeEmpty()
        ->and($scope->employeeIds)->toBeEmpty();
});

test('responses keep the documented envelope produced by the resources', function () {
    $c = Company::factory()->create();
    rpUser($c, ['reports.view', 'dashboard.view', 'search.use', 'attendance.view']);

    $this->getJson(rpUrl($c, 'reports'))->assertOk()->assertJsonStructure(['data' => [['key', 'requires_period', 'group_columns', 'metrics', 'can_export']]]);
    $this->getJson(rpUrl($c, 'reports/attendance?from=2026-03-01&to=2026-03-31'))->assertOk()
        ->assertJsonStructure(['data', 'totals', 'meta' => ['report', 'columns', 'filters', 'page', 'per_page', 'total_rows', 'last_page']]);
    $this->getJson(rpUrl($c, 'dashboard?from=2026-03-01&to=2026-03-31'))->assertOk()
        ->assertJsonStructure(['data' => ['indicators', 'unavailable'], 'meta' => ['filters']]);
    $this->getJson(rpUrl($c, 'search?q=ab'))->assertOk()->assertJsonStructure(['data' => ['results', 'skipped']]);
});
