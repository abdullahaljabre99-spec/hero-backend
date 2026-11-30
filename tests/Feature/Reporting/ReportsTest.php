<?php

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Lifecycle\Services\EmployeeOrganizationAsOfService;
use App\Domain\Organization\Models\Department;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Reporting\Services\OrganizationTimelines;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ReportingTestHelpers.php';

uses(RefreshDatabase::class);

function rpAttendance(Company $c, $employee, string $date, array $extra = []): AttendanceDailyResult
{
    return AttendanceDailyResult::factory()->create($extra + [
        'company_id' => $c->id, 'employee_id' => $employee->id, 'date' => $date,
    ]);
}

const RP_Q = 'from=2026-03-01&to=2026-03-31';

test('the Phase 15 permissions are seeded and granted to no role by default', function () {
    $this->seed(PermissionSeeder::class);

    foreach ([
        'reports.view',
        'reports.export',
        'dashboard.view',
        'search.use',
        'employees.scope.direct_reports',
    ] as $key) {
        $id = DB::table('permissions')->where('key', $key)->value('id');
        expect($id)->not->toBeNull()
            ->and(DB::table('role_permissions')->where('permission_id', $id)->count())->toBe(0);
    }
});

test('access requires reports.view and the caller\'s own company', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    rpUser($a, []);
    $this->getJson(rpUrl($a, 'reports'))->assertStatus(403);
    $this->getJson(rpUrl($a, 'reports/attendance?'.RP_Q))->assertStatus(403);

    rpUser($b, ['reports.view', 'attendance.view']);
    $this->getJson(rpUrl($a, 'reports/attendance?'.RP_Q))->assertStatus(403);
    $this->getJson(rpUrl($b, 'reports/attendance?'.RP_Q))->assertOk();
});

test('domain reports require both the entry permission and an explicit valid domain scope', function () {
    $c = Company::factory()->create();
    $routes = [
        'reports/employees?to=2026-03-31' => 'employees.view',
        'reports/new_hires?'.RP_Q => 'employees.view',
        'reports/attendance?'.RP_Q => 'attendance.view',
        'reports/leave?'.RP_Q => 'leave.requests.view',
        'reports/overtime?'.RP_Q => 'overtime.results.view',
        'reports/contracts?'.RP_Q => 'contracts.view',
        'reports/documents?'.RP_Q => 'employee_documents.view',
        'reports/terminations?'.RP_Q => 'terminations.view',
    ];

    rpUser($c, ['reports.view']);
    $this->getJson(rpUrl($c, 'reports'))->assertOk()->assertJsonPath('data', []);
    foreach (array_keys($routes) as $path) {
        $this->getJson(rpUrl($c, $path))->assertStatus(403);
    }

    rpUser($c, array_values(array_unique($routes)));
    $this->getJson(rpUrl($c, 'reports'))->assertStatus(403);
    foreach (array_keys($routes) as $path) {
        $this->getJson(rpUrl($c, $path))->assertStatus(403);
    }

    $grants = ['reports.view' => [['company', null]]];
    foreach (array_values(array_unique($routes)) as $permission) {
        $grants[$permission] = [];
    }
    rpUser($c, $grants);
    foreach (array_keys($routes) as $path) {
        $this->getJson(rpUrl($c, $path))->assertStatus(403);
    }

    rpUser($c, [
        'reports.view' => [],
        'attendance.view' => [['company', null]],
    ]);
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertStatus(403);

    $foreignBranch = rpBranch(Company::factory()->create());
    rpUser($c, [
        'reports.view' => [['company', null]],
        'attendance.view' => [['branch', $foreignBranch->id]],
    ]);
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertStatus(403);
});

test('each report is viewable with its declared domain permission even when it has no matching data', function () {
    $c = Company::factory()->create();
    $routes = [
        'reports/employees?to=2026-03-31' => 'employees.view',
        'reports/new_hires?'.RP_Q => 'employees.view',
        'reports/attendance?'.RP_Q => 'attendance.view',
        'reports/leave?'.RP_Q => 'leave.requests.view',
        'reports/overtime?'.RP_Q => 'overtime.results.view',
        'reports/contracts?'.RP_Q => 'contracts.view',
        'reports/documents?'.RP_Q => 'employee_documents.view',
        'reports/terminations?'.RP_Q => 'terminations.view',
    ];

    foreach ($routes as $path => $permission) {
        rpUser($c, ['reports.view', $permission]);
        $this->getJson(rpUrl($c, $path))->assertOk()->assertJsonPath('data', []);
    }
});

test('an unknown report is 404 and unauthenticated is 401', function () {
    $c = Company::factory()->create();
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertStatus(401);
    rpUser($c, ['reports.view']);
    $this->getJson(rpUrl($c, 'reports/nope?'.RP_Q))->assertStatus(404);
});

test('date range is validated, inclusive at both boundaries and capped', function () {
    $c = Company::factory()->create();
    rpUser($c, ['reports.view', 'attendance.view']);
    $e = rpEmployee($c);
    rpAttendance($c, $e, '2026-02-28');
    rpAttendance($c, $e, '2026-03-01');
    rpAttendance($c, $e, '2026-03-31');
    rpAttendance($c, $e, '2026-04-01');

    $this->getJson(rpUrl($c, 'reports/attendance?from=2026-03-10&to=2026-03-01'))->assertStatus(422)->assertJsonValidationErrors('to');
    $this->getJson(rpUrl($c, 'reports/attendance?from=2026-02-30&to=2026-03-01'))->assertStatus(422)->assertJsonValidationErrors('from');
    $this->getJson(rpUrl($c, 'reports/attendance'))->assertStatus(422)->assertJsonValidationErrors(['from', 'to']);
    $this->getJson(rpUrl($c, 'reports/attendance?from=2025-01-01&to=2026-03-01'))->assertStatus(422);

    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk()
        ->assertJsonPath('totals.0.days', 2);
});

test('an empty dataset returns no rows and no totals', function () {
    $c = Company::factory()->create();
    rpUser($c, ['reports.view', 'attendance.view']);

    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk()
        ->assertJsonPath('data', [])->assertJsonPath('totals', [])->assertJsonPath('meta.total_rows', 0);
});

test('valid permission scopes with no employee in their intersection return empty report data', function () {
    $c = Company::factory()->create();
    $reportBranch = rpBranch($c);
    $domainBranch = rpBranch($c);
    $reportEmployee = rpEmployee($c, ['branch_id' => $reportBranch->id]);
    $domainEmployee = rpEmployee($c, ['branch_id' => $domainBranch->id]);
    rpAttendance($c, $reportEmployee, '2026-03-05');
    rpAttendance($c, $domainEmployee, '2026-03-05');

    $user = rpUser($c, [
        'reports.view' => [['branch', $reportBranch->id]],
        'attendance.view' => [['branch', $domainBranch->id]],
    ]);
    $access = app(ReportAccess::class);
    $reportScope = $access->scopeFor($user, $c->id, 'reports.view');
    $domainScope = $access->scopeFor($user, $c->id, 'attendance.view');
    $employees = fn () => DB::table('employees')->where('company_id', $c->id);

    expect($reportScope->constrain($employees())->count())->toBe(1)
        ->and($domainScope->constrain($employees())->count())->toBe(1);

    $intersection = $access->requireScopeForPermissions(
        $user,
        $c->id,
        ['reports.view', 'attendance.view'],
    );
    expect($intersection->constrain($employees())->count())->toBe(0);

    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk()
        ->assertJsonPath('data', [])
        ->assertJsonPath('totals', [])
        ->assertJsonPath('meta.total_rows', 0);
});

test('attendance aggregates match the persisted daily results', function () {
    $c = Company::factory()->create();
    rpUser($c, ['reports.view', 'attendance.view']);
    $e1 = rpEmployee($c);
    $e2 = rpEmployee($c);
    rpAttendance($c, $e1, '2026-03-02', ['work_minutes' => 480, 'late_minutes' => 10]);
    rpAttendance($c, $e1, '2026-03-03', ['work_minutes' => 450, 'late_minutes' => 0]);
    rpAttendance($c, $e1, '2026-03-04', ['day_status' => AttendanceDailyResult::STATUS_ABSENT, 'work_minutes' => 0]);
    rpAttendance($c, $e2, '2026-03-02', ['work_minutes' => 400, 'late_minutes' => 5]);

    $res = $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk();
    $res->assertJsonPath('meta.total_rows', 2)
        ->assertJsonPath('totals.0.employees', 2)
        ->assertJsonPath('totals.0.days', 4)
        ->assertJsonPath('totals.0.present_days', 3)
        ->assertJsonPath('totals.0.absent_days', 1)
        ->assertJsonPath('totals.0.late_days', 2)
        ->assertJsonPath('totals.0.work_minutes', 1330)
        ->assertJsonPath('totals.0.late_minutes', 15);

    $row = collect($res->json('data'))->firstWhere('employee_id', $e1->id);
    expect($row['days'])->toBe(3)->and($row['work_minutes'])->toBe(930);
});

test('two companies are strictly isolated', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    rpUser($a, ['reports.view', 'attendance.view']);
    rpAttendance($a, rpEmployee($a), '2026-03-05');
    rpAttendance($b, rpEmployee($b), '2026-03-05');
    rpAttendance($b, rpEmployee($b), '2026-03-06');

    $this->getJson(rpUrl($a, 'reports/attendance?'.RP_Q))->assertOk()->assertJsonPath('totals.0.days', 1);
    // A foreign employee id yields nothing rather than leaking.
    $foreign = DB::table('employees')->where('company_id', $b->id)->value('id');
    $this->getJson(rpUrl($a, 'reports/attendance?'.RP_Q.'&employee_id='.$foreign))->assertOk()->assertJsonPath('data', []);
});

test('report scopes limit rows to branch and current direct reports and fail closed for invalid or missing scope', function () {
    $c = Company::factory()->create();
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    $in = rpEmployee($c, ['branch_id' => $b1->id]);
    $out = rpEmployee($c, ['branch_id' => $b2->id]);
    foreach ([$in, $out] as $e) {
        rpAttendance($c, $e, '2026-03-05');
    }

    rpUser($c, [
        'reports.view' => [['branch', $b1->id]],
        'attendance.view' => [['branch', $b1->id]],
    ]);
    $res = $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk();
    expect(array_column($res->json('data'), 'employee_id'))->toBe([$in->id]);

    $manager = rpEmployee($c);
    $report = rpEmployee($c, ['manager_id' => $manager->id]);
    $indirectReport = rpEmployee($c, ['manager_id' => $report->id]);
    $formerDirect = rpEmployee($c, ['manager_id' => $manager->id]);
    $newManager = rpEmployee($c);
    $formerDirect->update(['manager_id' => $newManager->id]);
    rpAttendance($c, $report, '2026-03-05');
    rpAttendance($c, $indirectReport, '2026-03-05');
    rpAttendance($c, $formerDirect, '2026-03-05');
    rpUser($c, [
        'reports.view' => [['employees_under_manager', null]],
        'attendance.view' => [['employees_under_manager', null]],
    ], $manager);
    $res = $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk();
    expect(array_column($res->json('data'), 'employee_id'))->toBe([$report->id]);

    rpUser($c, [
        'reports.view' => [['team', null]],
        'attendance.view' => [['team', null]],
    ]);
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertStatus(403);

    rpUser($c, ['reports.view' => [], 'attendance.view' => []]);
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertStatus(403);

    rpUser($c, [
        'reports.view' => [['company', null]],
        'attendance.view' => [['company', null]],
    ]);
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk()->assertJsonPath('meta.total_rows', 5);
});

test('report and domain scopes intersect instead of widening access', function () {
    $c = Company::factory()->create();
    $branchIn = rpBranch($c);
    $branchOut = rpBranch($c);
    $departmentIn = Department::factory()->create(['company_id' => $c->id]);
    $departmentOut = Department::factory()->create(['company_id' => $c->id]);
    $inBoth = rpEmployee($c, ['branch_id' => $branchIn->id, 'department_id' => $departmentIn->id]);
    $inReportOnly = rpEmployee($c, ['branch_id' => $branchIn->id, 'department_id' => $departmentOut->id]);
    $inDomainOnly = rpEmployee($c, ['branch_id' => $branchOut->id, 'department_id' => $departmentIn->id]);
    $leaveType = LeaveType::factory()->create(['company_id' => $c->id]);

    foreach ([$inBoth, $inReportOnly, $inDomainOnly] as $employee) {
        rpAttendance($c, $employee, '2026-03-05');
        LeaveRequest::factory()->create([
            'company_id' => $c->id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => '2026-03-05',
        ]);
        $assignment = OvertimeAssignment::factory()->create([
            'company_id' => $c->id,
            'employee_id' => $employee->id,
        ]);
        OvertimeResult::factory()->create([
            'company_id' => $c->id,
            'employee_id' => $employee->id,
            'overtime_assignment_id' => $assignment->id,
            'date' => '2026-03-05',
        ]);
    }

    rpUser($c, [
        'reports.view' => [['branch', $branchIn->id]],
        'employees.view' => [['department', $departmentIn->id]],
        'attendance.view' => [['department', $departmentIn->id]],
        'leave.requests.view' => [['department', $departmentIn->id]],
        'overtime.results.view' => [['department', $departmentIn->id]],
    ]);

    $employees = $this->getJson(rpUrl($c, 'reports/employees?to=2026-03-31'))->assertOk();
    expect(array_column($employees->json('data'), 'employee_id'))->toBe([$inBoth->id]);

    $response = $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk();
    expect(array_column($response->json('data'), 'employee_id'))->toBe([$inBoth->id]);

    $leave = $this->getJson(rpUrl($c, 'reports/leave?'.RP_Q))->assertOk();
    expect(array_column($leave->json('data'), 'employee_id'))->toBe([$inBoth->id]);

    $overtime = $this->getJson(rpUrl($c, 'reports/overtime?'.RP_Q))->assertOk();
    expect(array_column($overtime->json('data'), 'employee_id'))->toBe([$inBoth->id]);
});

test('sensitive report scope intersects with the reports.view scope', function () {
    $c = Company::factory()->create();
    $allowedDepartment = Department::factory()->create(['company_id' => $c->id]);
    $otherDepartment = Department::factory()->create(['company_id' => $c->id]);
    $allowed = rpEmployee($c, ['department_id' => $allowedDepartment->id]);
    $outside = rpEmployee($c, ['department_id' => $otherDepartment->id]);
    Contract::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $allowed->id,
        'end_date' => '2026-03-20',
    ]);
    Contract::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $outside->id,
        'end_date' => '2026-03-20',
    ]);

    rpUser($c, [
        'reports.view' => [['company', null]],
        'contracts.view' => [['department', $allowedDepartment->id]],
    ]);

    $report = $this->getJson(rpUrl($c, 'reports/contracts?'.RP_Q))->assertOk();
    expect(array_column($report->json('data'), 'employee_id'))->toBe([$allowed->id]);
});

test('branch filters use the organization at the record date, not the current one', function () {
    $c = Company::factory()->create();
    $old = rpBranch($c);
    $new = rpBranch($c);
    $e = rpEmployee($c, ['branch_id' => $old->id]);
    rpMoveBranch($e, $old->id, $new->id, '2026-03-10');
    rpAttendance($c, $e, '2026-03-05');
    rpAttendance($c, $e, '2026-03-09');
    rpAttendance($c, $e, '2026-03-10');
    rpAttendance($c, $e, '2026-03-20');
    rpUser($c, ['reports.view', 'attendance.view']);

    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q.'&branch_id='.$old->id))->assertOk()
        ->assertJsonPath('totals.0.days', 2)->assertJsonPath('data.0.branch_id', $old->id);
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q.'&branch_id='.$new->id))->assertOk()
        ->assertJsonPath('totals.0.days', 2)->assertJsonPath('data.0.branch_id', $new->id);

    // Unfiltered: the same employee appears once per organization, totals still count each day once.
    $all = $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q))->assertOk();
    expect($all->json('meta.total_rows'))->toBe(2)->and($all->json('totals.0.days'))->toBe(4);
});

test('filters combine: department, job, section, employee and status', function () {
    $c = Company::factory()->create();
    $e1 = rpEmployee($c);
    $e2 = rpEmployee($c);
    rpAttendance($c, $e1, '2026-03-05');
    rpAttendance($c, $e1, '2026-03-06', ['day_status' => AttendanceDailyResult::STATUS_ABSENT]);
    rpAttendance($c, $e2, '2026-03-05');
    rpUser($c, ['reports.view', 'attendance.view']);

    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q.'&employee_id='.$e1->id.'&status=absent'))->assertOk()
        ->assertJsonPath('totals.0.days', 1)->assertJsonPath('totals.0.absent_days', 1);
    // Organization filters that match nobody return nothing (no cross-row leakage).
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q.'&department_id=999999'))->assertOk()->assertJsonPath('data', []);
    $this->getJson(rpUrl($c, 'reports/attendance?'.RP_Q.'&job_id=999999&section_id=999999'))->assertOk()->assertJsonPath('data', []);
});

test('leave totals are grouped by status and joins do not duplicate requests', function () {
    $c = Company::factory()->create();
    $e = rpEmployee($c);
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    // Several history rows must not multiply the request.
    rpMoveBranch($e, null, $b1->id, '2026-01-01');
    rpMoveBranch($e, $b1->id, $b2->id, '2026-02-01');
    $type = LeaveType::factory()->create(['company_id' => $c->id]);
    LeaveRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $type->id,
        'start_date' => '2026-03-10', 'end_date' => '2026-03-11', 'number_of_days' => 2, 'status' => 'approved']);
    LeaveRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $type->id,
        'start_date' => '2026-03-20', 'end_date' => '2026-03-20', 'number_of_days' => 1, 'status' => 'rejected']);
    rpUser($c, ['reports.view', 'leave.requests.view']);

    $res = $this->getJson(rpUrl($c, 'reports/leave?'.RP_Q))->assertOk();
    $totals = collect($res->json('totals'))->keyBy('status');
    expect($totals['approved']['requests'])->toBe(1)->and((float) $totals['approved']['days'])->toBe(2.0)
        ->and($totals['rejected']['requests'])->toBe(1);

    $this->getJson(rpUrl($c, 'reports/leave?'.RP_Q.'&status=approved'))->assertOk()->assertJsonCount(1, 'totals');
});

test('payroll report is no longer registered or exposed', function () {
    $company = Company::factory()->create();
    rpUser($company, ['reports.view', 'payroll.view']);

    $catalogue = $this->getJson(rpUrl($company, 'reports'))->assertOk();
    expect(array_column($catalogue->json('data'), 'key'))->not->toContain('payroll');

    $this->getJson(rpUrl($company, 'reports/payroll?'.RP_Q))->assertNotFound();
});

test('employees report exposes no salary fields; contracts report hides salary and needs contracts.view', function () {
    $c = Company::factory()->create();
    $e = rpEmployee($c, ['current_salary' => '7777.00']);
    Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'end_date' => '2026-03-20', 'salary_amount' => '8888.00']);
    rpUser($c, ['reports.view', 'employees.view']);

    $res = $this->getJson(rpUrl($c, 'reports/employees?to=2026-03-31'))->assertOk();
    expect(json_encode($res->json()))->not->toContain('7777')->not->toContain('salary');
    $res->assertJsonPath('totals.0.records', 1);

    $this->getJson(rpUrl($c, 'reports/contracts?'.RP_Q))->assertStatus(403);
    rpUser($c, ['reports.view', 'contracts.view']);
    $res = $this->getJson(rpUrl($c, 'reports/contracts?'.RP_Q))->assertOk()->assertJsonPath('totals.0.contracts', 1);
    expect(json_encode($res->json()))->not->toContain('8888');
    // The employees report takes an as-of date, not a period.
    $this->getJson(rpUrl($c, 'reports/employees?from=2026-03-01&to=2026-03-31'))->assertStatus(422);
});

test('export is CSV, needs reports.export and applies the same scope as the report', function () {
    $c = Company::factory()->create();
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    $in = rpEmployee($c, ['branch_id' => $b1->id, 'first_name' => '=HYPERLINK("x")']);
    $out = rpEmployee($c, ['branch_id' => $b2->id]);
    rpAttendance($c, $in, '2026-03-05');
    rpAttendance($c, $out, '2026-03-05');

    rpUser($c, [
        'reports.view' => [['branch', $b1->id]],
        'attendance.view' => [['branch', $b1->id]],
    ]);
    $this->get(rpUrl($c, 'reports/attendance/export?'.RP_Q))->assertStatus(403);

    rpUser($c, ['reports.view', 'reports.export']);
    $this->get(rpUrl($c, 'reports/attendance/export?'.RP_Q))->assertStatus(403);

    rpUser($c, [
        'reports.view' => [['company', null]],
        'reports.export' => [],
        'attendance.view' => [['company', null]],
    ]);
    $this->get(rpUrl($c, 'reports/attendance/export?'.RP_Q))->assertStatus(403);

    rpUser($c, [
        'reports.view' => [['company', null]],
        'reports.export' => [['branch', $b1->id]],
        'attendance.view' => [['company', null]],
    ]);
    $res = $this->get(rpUrl($c, 'reports/attendance/export?'.RP_Q))->assertOk();
    expect($res->headers->get('content-type'))->toContain('text/csv');
    $csv = $res->streamedContent();
    expect($csv)->toContain($in->employee_number)->not->toContain($out->employee_number)
        ->and($csv)->toContain("'=HYPERLINK")->not->toContain(',=HYPERLINK');

    // reports.export alone is not enough: the report itself must be viewable.
    rpUser($c, ['reports.export', 'attendance.view']);
    $this->get(rpUrl($c, 'reports/attendance/export?'.RP_Q))->assertStatus(403);
    // Validation applies to exports too.
    rpUser($c, ['reports.view', 'reports.export', 'attendance.view']);
    $this->getJson(rpUrl($c, 'reports/attendance/export?from=2026-03-10&to=2026-03-01'))->assertStatus(422);
});

test('the set-based organization timeline equals the Phase 12 as-of service', function () {
    $c = Company::factory()->create();
    [$a, $b, $d] = [rpBranch($c), rpBranch($c), rpBranch($c)];
    $withHistory = rpEmployee($c, ['branch_id' => $a->id]);
    rpMoveBranch($withHistory, $a->id, $b->id, '2026-02-01');
    rpMoveBranch($withHistory, $b->id, $d->id, '2026-03-01');
    $plain = rpEmployee($c, ['branch_id' => $a->id]);

    $timelines = new OrganizationTimelines;
    $timelines->load($c->id, [$withHistory->id, $plain->id]);
    $service = app(EmployeeOrganizationAsOfService::class);

    foreach (['2026-01-15', '2026-02-01', '2026-02-20', '2026-03-01', '2026-04-01'] as $date) {
        foreach ([$withHistory, $plain] as $emp) {
            $expected = $service->forDate($emp->fresh(), $date);
            expect($timelines->at($emp->id, $date))->toEqual($expected);
        }
    }
});

test('new hires, overtime, documents and terminations reports use their own date field and period', function () {
    $c = Company::factory()->create();
    $hired = rpEmployee($c, ['hire_date' => '2026-03-31']);
    rpEmployee($c, ['hire_date' => '2026-04-01']);
    OvertimeResult::factory()->create(['company_id' => $c->id, 'employee_id' => $hired->id,
        'overtime_assignment_id' => OvertimeAssignment::factory()->create(['company_id' => $c->id, 'employee_id' => $hired->id])->id,
        'date' => '2026-03-15', 'expected_minutes' => 120, 'actual_minutes' => 100, 'approved_minutes' => 90, 'status' => 'approved_for_payroll']);
    EmployeeDocument::factory()->create(['company_id' => $c->id, 'employee_id' => $hired->id, 'expiry_date' => '2026-03-31']);
    EmployeeDocument::factory()->create(['company_id' => $c->id, 'employee_id' => $hired->id, 'expiry_date' => '2027-01-01']);

    rpUser($c, [
        'reports.view', 'employees.view', 'overtime.results.view',
        'employee_documents.view', 'terminations.view',
    ]);
    $this->getJson(rpUrl($c, 'reports/new_hires?'.RP_Q))->assertOk()->assertJsonPath('totals.0.hires', 1);
    $this->getJson(rpUrl($c, 'reports/overtime?'.RP_Q))->assertOk()
        ->assertJsonPath('totals.0.expected_minutes', 120)->assertJsonPath('totals.0.actual_minutes', 100)->assertJsonPath('totals.0.approved_minutes', 90);
    $this->getJson(rpUrl($c, 'reports/documents?'.RP_Q))->assertOk()->assertJsonPath('totals.0.documents', 1);
    $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q))->assertOk()->assertJsonPath('data', []);
    $this->getJson(rpUrl($c, 'reports/employees?to=2026-03-31'))->assertOk()->assertJsonPath('totals.0.records', 1);
});
