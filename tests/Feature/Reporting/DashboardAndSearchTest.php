<?php

use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/ReportingTestHelpers.php';

uses(RefreshDatabase::class);

test('the dashboard needs dashboard.view and its figures equal the report totals', function () {
    $c = Company::factory()->create();
    $e = rpEmployee($c, ['hire_date' => '2026-03-02']);
    AttendanceDailyResult::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-03-05',
        'day_status' => AttendanceDailyResult::STATUS_ABSENT]);
    AttendanceDailyResult::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-03-06', 'late_minutes' => 7]);
    Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'end_date' => '2026-03-20']);
    $q = 'from=2026-03-01&to=2026-03-31';

    rpUser($c, ['reports.view']);
    $this->getJson(rpUrl($c, 'dashboard?'.$q))->assertStatus(403);

    rpUser($c, ['dashboard.view', 'employees.view', 'attendance.view', 'contracts.view']);
    $res = $this->getJson(rpUrl($c, 'dashboard?'.$q))->assertOk();
    $res->assertJsonPath('data.indicators.absence_days', 1)
        ->assertJsonPath('data.indicators.late_minutes', 7)
        ->assertJsonPath('data.indicators.new_employees', 1)
        ->assertJsonPath('data.indicators.contracts_expiring', 1)
        ->assertJsonPath('data.indicators.total_employees', 1);
    // Payroll was not authorized: unavailable, never computed.
    expect($res->json('data.unavailable'))->toContain('payroll_cost')
        ->and($res->json('data.indicators'))->not->toHaveKey('payroll_cost');
    rpUser($c, ['dashboard.view', 'contracts.view' => []]);
    $res = $this->getJson(rpUrl($c, 'dashboard?'.$q))->assertOk();
    expect($res->json('data.unavailable'))->toContain('contract_expiry')
        ->and($res->json('data.indicators'))->not->toHaveKey('contracts_expiring');
    $this->getJson(rpUrl($c, 'dashboard?from=2026-03-31&to=2026-03-01'))->assertStatus(422);
});

test('the dashboard hides indicators when either entry or domain permission is absent', function () {
    $c = Company::factory()->create();
    $employee = rpEmployee($c, ['hire_date' => '2026-03-02']);
    AttendanceDailyResult::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $employee->id,
        'date' => '2026-03-05',
        'day_status' => AttendanceDailyResult::STATUS_ABSENT,
    ]);
    $query = 'from=2026-03-01&to=2026-03-31';

    rpUser($c, ['employees.view', 'attendance.view', 'leave.requests.view', 'overtime.results.view']);
    $this->getJson(rpUrl($c, 'dashboard?'.$query))->assertStatus(403);

    rpUser($c, ['dashboard.view']);
    $response = $this->getJson(rpUrl($c, 'dashboard?'.$query))->assertOk();
    $indicators = $response->json('data.indicators');
    expect($indicators)->not->toHaveKey('total_employees')
        ->not->toHaveKey('new_employees')
        ->not->toHaveKey('absence_days')
        ->not->toHaveKey('late_days')
        ->not->toHaveKey('late_minutes')
        ->not->toHaveKey('approved_leave_requests')
        ->not->toHaveKey('approved_leave_days')
        ->not->toHaveKey('overtime_approved_minutes')
        ->and($response->json('data.unavailable'))->toContain(
            'total_employees', 'new_employees', 'absence', 'leaves', 'overtime',
        );
});

test('the dashboard honours the dashboard.view data scope and company isolation', function () {
    $c = Company::factory()->create();
    $other = Company::factory()->create();
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    foreach ([[$c, $b1], [$c, $b2]] as [$co, $br]) {
        $e = rpEmployee($co, ['branch_id' => $br->id]);
        AttendanceDailyResult::factory()->create(['company_id' => $co->id, 'employee_id' => $e->id, 'date' => '2026-03-05',
            'day_status' => AttendanceDailyResult::STATUS_ABSENT]);
    }
    AttendanceDailyResult::factory()->create(['company_id' => $other->id, 'date' => '2026-03-05', 'day_status' => AttendanceDailyResult::STATUS_ABSENT]);

    rpUser($c, [
        'dashboard.view' => [['branch', $b1->id]],
        'attendance.view' => [['branch', $b1->id]],
    ]);
    $this->getJson(rpUrl($c, 'dashboard?from=2026-03-01&to=2026-03-31'))->assertOk()->assertJsonPath('data.indicators.absence_days', 1);
    rpUser($c, ['dashboard.view' => []]);
    $this->getJson(rpUrl($c, 'dashboard?from=2026-03-01&to=2026-03-31'))->assertStatus(403);
    rpUser($c, ['dashboard.view' => [['company', null]], 'attendance.view' => [['company', null]]]);
    $this->getJson(rpUrl($c, 'dashboard?from=2026-03-01&to=2026-03-31'))->assertOk()->assertJsonPath('data.indicators.absence_days', 2);
});

test('dashboard domain scopes intersect with the dashboard entry scope', function () {
    $c = Company::factory()->create();
    $branchIn = rpBranch($c);
    $branchOut = rpBranch($c);
    $departmentIn = Department::factory()->create(['company_id' => $c->id]);
    $departmentOut = Department::factory()->create(['company_id' => $c->id]);
    $inBoth = rpEmployee($c, ['branch_id' => $branchIn->id, 'department_id' => $departmentIn->id]);
    $inDashboardOnly = rpEmployee($c, ['branch_id' => $branchIn->id, 'department_id' => $departmentOut->id]);
    $inDomainOnly = rpEmployee($c, ['branch_id' => $branchOut->id, 'department_id' => $departmentIn->id]);

    foreach ([$inBoth, $inDashboardOnly, $inDomainOnly] as $employee) {
        AttendanceDailyResult::factory()->create([
            'company_id' => $c->id,
            'employee_id' => $employee->id,
            'date' => '2026-03-05',
            'day_status' => AttendanceDailyResult::STATUS_ABSENT,
        ]);
    }

    rpUser($c, [
        'dashboard.view' => [['branch', $branchIn->id]],
        'attendance.view' => [['department', $departmentIn->id]],
    ]);

    $response = $this->getJson(rpUrl($c, 'dashboard?from=2026-03-01&to=2026-03-31'))->assertOk();
    expect($response->json('data.indicators.absence_days'))->toBe(1);
});

test('department scopes restrict dashboard and every searchable entity', function () {
    $c = Company::factory()->create();
    $allowedDepartment = Department::factory()->create(['company_id' => $c->id]);
    $otherDepartment = Department::factory()->create(['company_id' => $c->id]);
    $allowedJob = Job::factory()->withoutUnit()->create(['company_id' => $c->id, 'title' => 'Scoped Specialist']);
    $otherJob = Job::factory()->withoutUnit()->create(['company_id' => $c->id, 'title' => 'Scoped Specialist Outside']);
    $allowed = rpEmployee($c, [
        'department_id' => $allowedDepartment->id,
        'job_id' => $allowedJob->id,
        'first_name' => 'Scoped',
        'last_name' => 'Specialist',
    ]);
    rpEmployee($c, [
        'department_id' => $otherDepartment->id,
        'job_id' => $otherJob->id,
        'first_name' => 'Scoped',
        'last_name' => 'Specialist',
    ]);

    rpUser($c, [
        'dashboard.view' => [['department', $allowedDepartment->id]],
        'employees.view' => [['department', $allowedDepartment->id]],
        'search.use' => [['department', $allowedDepartment->id]],
    ]);

    $this->getJson(rpUrl($c, 'dashboard?from=2026-03-01&to=2026-03-31'))
        ->assertOk()->assertJsonPath('data.indicators.total_employees', 1);

    $search = $this->getJson(rpUrl($c, 'search?q=Specialist&entities[]=employee&entities[]=job'))->assertOk();
    expect(array_column($search->json('data.results.employee'), 'id'))->toBe([$allowed->id])
        ->and(array_column($search->json('data.results.job'), 'id'))->toBe([$allowedJob->id]);
});

test('sensitive search scope intersects with the search permission scope', function () {
    $c = Company::factory()->create();
    $allowedDepartment = Department::factory()->create(['company_id' => $c->id]);
    $otherDepartment = Department::factory()->create(['company_id' => $c->id]);
    $allowed = rpEmployee($c, [
        'department_id' => $allowedDepartment->id,
        'first_name' => 'Nadia',
    ]);
    $outside = rpEmployee($c, [
        'department_id' => $otherDepartment->id,
        'first_name' => 'Nadia',
    ]);
    Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $allowed->id]);
    Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $outside->id]);

    rpUser($c, [
        'search.use' => [['company', null]],
        'contracts.view' => [['department', $allowedDepartment->id]],
    ]);

    $search = $this->getJson(rpUrl($c, 'search?q=nadia&entities[]=contract'))->assertOk();
    expect(array_column($search->json('data.results.contract'), 'employee_id'))->toBe([$allowed->id]);
});

test('manager scopes expose direct reports only in dashboard and search', function () {
    $c = Company::factory()->create();
    $manager = rpEmployee($c, ['first_name' => 'Manager']);
    $direct = rpEmployee($c, ['manager_id' => $manager->id, 'first_name' => 'Zainab']);
    $indirect = rpEmployee($c, ['manager_id' => $direct->id, 'first_name' => 'Zainab']);
    $formerDirect = rpEmployee($c, ['manager_id' => $manager->id, 'first_name' => 'Zainab']);
    $newManager = rpEmployee($c, ['first_name' => 'New manager']);
    $formerDirect->update(['manager_id' => $newManager->id]);
    foreach ([$direct, $indirect, $formerDirect] as $employee) {
        AttendanceDailyResult::factory()->create([
            'company_id' => $c->id,
            'employee_id' => $employee->id,
            'date' => '2026-03-05',
            'day_status' => AttendanceDailyResult::STATUS_ABSENT,
        ]);
    }

    rpUser($c, [
        'dashboard.view' => [['employees_under_manager', null]],
        'employees.view' => [['employees_under_manager', null]],
        'attendance.view' => [['employees_under_manager', null]],
        'search.use' => [['employees_under_manager', null]],
    ], $manager);

    $dashboard = $this->getJson(rpUrl($c, 'dashboard?from=2026-03-01&to=2026-03-31'))->assertOk();
    $dashboard->assertJsonPath('data.indicators.absence_days', 1)
        ->assertJsonPath('data.indicators.total_employees', 1);

    $search = $this->getJson(rpUrl($c, 'search?q=zainab&entities[]=employee'))->assertOk();
    expect(array_column($search->json('data.results.employee'), 'id'))->toBe([$direct->id]);
});

test('search needs search.use, validates input and reports vacancy as unsupported', function () {
    $c = Company::factory()->create();
    rpUser($c, []);
    $this->getJson(rpUrl($c, 'search?q=ann'))->assertStatus(403);

    rpUser($c, ['search.use' => []]);
    $this->getJson(rpUrl($c, 'search?q=ann'))->assertStatus(403);

    rpUser($c, ['search.use']);
    $this->getJson(rpUrl($c, 'search?q=a'))->assertStatus(422);
    $this->getJson(rpUrl($c, 'search?q=ann&entities[]=bogus'))->assertStatus(422);
    $res = $this->getJson(rpUrl($c, 'search?q=ann&entities[]=vacancy'))->assertOk();
    expect($res->json('data.skipped'))->toBe([['entity' => 'vacancy', 'reason' => 'unsupported']]);
});

test('search finds employees and numbers within company and data scope only', function () {
    $c = Company::factory()->create();
    $other = Company::factory()->create();
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    $mine = rpEmployee($c, ['branch_id' => $b1->id, 'first_name' => 'Zainab', 'employee_number' => 'ZZ-100']);
    rpEmployee($c, ['branch_id' => $b2->id, 'first_name' => 'Zainab', 'employee_number' => 'ZZ-200']);
    rpEmployee($other, ['first_name' => 'Zainab', 'employee_number' => 'ZZ-300']);

    rpUser($c, ['search.use']);
    $res = $this->getJson(rpUrl($c, 'search?q=zainab&entities[]=employee'))->assertOk();
    expect($res->json('data.results.employee'))->toHaveCount(2);
    $res = $this->getJson(rpUrl($c, 'search?q=ZZ-&entities[]=employee_number'))->assertOk();
    expect(array_column($res->json('data.results.employee_number'), 'employee_number'))->toEqualCanonicalizing(['ZZ-100', 'ZZ-200']);

    rpUser($c, ['search.use' => [['branch', $b1->id]]]);
    $res = $this->getJson(rpUrl($c, 'search?q=zainab&entities[]=employee'))->assertOk();
    expect(array_column($res->json('data.results.employee'), 'id'))->toBe([$mine->id]);
});

test('sensitive search entities are skipped without their domain permission and wildcards are literal', function () {
    $c = Company::factory()->create();
    $e = rpEmployee($c, ['first_name' => 'Samir', 'last_name' => '100%']);
    Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id]);

    rpUser($c, ['search.use']);
    $res = $this->getJson(rpUrl($c, 'search?q=samir&entities[]=contract'))->assertOk();
    expect($res->json('data.skipped'))->toBe([['entity' => 'contract', 'reason' => 'permission']])
        ->and($res->json('data.results'))->toBe([]);

    rpUser($c, ['search.use', 'contracts.view']);
    $res = $this->getJson(rpUrl($c, 'search?q=samir&entities[]=contract'))->assertOk();
    expect($res->json('data.results.contract'))->toHaveCount(1);

    $this->getJson(rpUrl($c, 'search?q=%25%25&entities[]=employee'))->assertOk()->assertJsonCount(0, 'data.results.employee');
    $this->getJson(rpUrl($c, 'search?q=100%25&entities[]=employee'))->assertOk()->assertJsonCount(1, 'data.results.employee');
});

test('every searchable entity executes against the real schema for an authorized caller', function () {
    $c = Company::factory()->create();
    $e = rpEmployee($c, ['first_name' => 'Nadia']);
    Job::factory()->create(['company_id' => $c->id, 'title' => 'Nadia Analyst', 'unit_id' => null]);
    EmployeeDocument::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id]);

    rpUser($c, ['search.use', 'hr_services.requests.view', 'financial_requests.view', 'contracts.view', 'employee_documents.view']);
    $res = $this->getJson(rpUrl($c, 'search?q=nadia'))->assertOk();

    expect($res->json('data.skipped'))->toBe([['entity' => 'vacancy', 'reason' => 'unsupported']])
        ->and(array_keys($res->json('data.results')))->toEqualCanonicalizing(['employee', 'employee_number', 'request', 'leave', 'loan', 'contract', 'document', 'job'])
        ->and($res->json('data.results.employee'))->toHaveCount(1)
        ->and($res->json('data.results.job'))->toHaveCount(1)
        ->and($res->json('data.results.document'))->toHaveCount(1);
});
