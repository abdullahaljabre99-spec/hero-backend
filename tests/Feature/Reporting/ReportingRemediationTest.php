<?php

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Organization\Models\Job;
use App\Domain\Termination\Models\TerminationCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/ReportingTestHelpers.php';
require_once __DIR__.'/../Termination/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

/** Phase 15 remediation: reports/search asserted with matching AND non-matching rows (not just empty data). */
if (! function_exists('rrTermination')) {
    function rrTermination(Company $company, $employee, $reason, string $effective, string $status = 'draft'): TerminationCase
    {
        return TerminationCase::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'employee_id' => $employee->id, 'termination_reason_id' => $reason->id,
            'status' => $status, 'request_date' => '2026-02-01', 'effective_date' => $effective,
            // The database allows one open case per employee: key set while open, NULL once terminal.
            'open_employee_key' => in_array($status, ['closed', 'cancelled', 'rejected'], true) ? null : $employee->id,
        ]);
    }
}

test('terminations report returns matching cases, excludes non-matching and respects both date boundaries', function () {
    $c = Company::factory()->create();
    $reason = tmReason($c);
    $in = rpEmployee($c);
    $first = rpEmployee($c);
    $last = rpEmployee($c);
    $before = rpEmployee($c);
    $after = rpEmployee($c);
    rrTermination($c, $in, $reason, '2026-03-15');
    rrTermination($c, $first, $reason, '2026-03-01');
    rrTermination($c, $last, $reason, '2026-03-31');
    rrTermination($c, $before, $reason, '2026-02-28');
    rrTermination($c, $after, $reason, '2026-04-01');
    rpUser($c, ['reports.view', 'terminations.view']);

    $res = $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q))->assertOk();
    expect($res->json('data'))->toHaveCount(3)
        ->and(array_sum(array_column($res->json('totals'), 'cases')))->toBe(3)
        ->and(array_column($res->json('data'), 'employee_id'))->toEqualCanonicalizing([$in->id, $first->id, $last->id]);
});

test('terminations report filters by status, employee and organization and groups by status', function () {
    $c = Company::factory()->create();
    $reason = tmReason($c);
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    $a = rpEmployee($c, ['branch_id' => $b1->id]);
    $b = rpEmployee($c, ['branch_id' => $b2->id]);
    $d = rpEmployee($c, ['branch_id' => $b1->id]);
    rrTermination($c, $a, $reason, '2026-03-10', 'draft');
    rrTermination($c, $b, $reason, '2026-03-11', 'closed');
    rrTermination($c, $d, $reason, '2026-03-12', 'closed');
    rpUser($c, ['reports.view', 'terminations.view']);

    $totals = collect($this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q))->assertOk()->json('totals'))->keyBy('status');
    expect($totals['draft']['cases'])->toBe(1)->and($totals['closed']['cases'])->toBe(2);

    $res = $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q.'&status=closed'))->assertOk();
    expect($res->json('data'))->toHaveCount(2)->and($res->json('totals'))->toHaveCount(1);

    $res = $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q.'&employee_id='.$b->id))->assertOk();
    expect(array_column($res->json('data'), 'employee_id'))->toBe([$b->id]);

    $res = $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q.'&branch_id='.$b1->id))->assertOk();
    expect(array_column($res->json('data'), 'employee_id'))->toEqualCanonicalizing([$a->id, $d->id]);
});

test('terminations report needs terminations.view, is company isolated and honours the data scope', function () {
    $c = Company::factory()->create();
    $other = Company::factory()->create();
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    $mine = rpEmployee($c, ['branch_id' => $b1->id]);
    $theirs = rpEmployee($c, ['branch_id' => $b2->id]);
    $foreign = rpEmployee($other);
    rrTermination($c, $mine, tmReason($c), '2026-03-10');
    rrTermination($c, $theirs, tmReason($c, 'dismissal', 'terminated'), '2026-03-11');
    rrTermination($other, $foreign, tmReason($other), '2026-03-12');

    rpUser($c, ['reports.view']);
    $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q))->assertStatus(403);

    rpUser($c, ['reports.view', 'terminations.view']);
    $res = $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q))->assertOk();
    expect(array_column($res->json('data'), 'employee_id'))->toEqualCanonicalizing([$mine->id, $theirs->id]);

    rpUser($c, ['reports.view' => [['branch', $b1->id]], 'terminations.view']);
    $res = $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q))->assertOk();
    expect(array_column($res->json('data'), 'employee_id'))->toBe([$mine->id]);

    // Another company's employee id is never reachable through the filter.
    rpUser($c, ['reports.view', 'terminations.view']);
    $res = $this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q.'&employee_id='.$foreign->id))->assertOk();
    expect($res->json('data'))->toBe([]);
});

test('search returns matching rows for every entity and excludes non-matching and other-company rows', function () {
    $c = Company::factory()->create();
    $other = Company::factory()->create();
    $match = rpEmployee($c, ['first_name' => 'Rania', 'last_name' => 'Haddad', 'employee_number' => 'RH-1']);
    $noise = rpEmployee($c, ['first_name' => 'Omar', 'last_name' => 'Said', 'employee_number' => 'OS-1']);
    $foreign = rpEmployee($other, ['first_name' => 'Rania', 'employee_number' => 'RH-9']);

    $leaveType = LeaveType::factory()->create(['company_id' => $c->id, 'name' => 'Sabbatical']);
    $leave = LeaveRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $match->id, 'leave_type_id' => $leaveType->id]);
    LeaveRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $noise->id, 'leave_type_id' => $leaveType->id]);

    $loanType = FinancialRequestType::factory()->create(['company_id' => $c->id]);
    $loan = FinancialRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $match->id,
        'financial_request_type_id' => $loanType->id, 'requested_by_user_id' => User::factory()->create(['company_id' => $c->id])->id]);

    $catalog = ServiceCatalogItem::query()->create(['company_id' => $c->id, 'code' => 'LET', 'name' => 'Salary letter']);
    $request = ServiceRequest::query()->create(['company_id' => $c->id, 'employee_id' => $match->id,
        'service_catalog_item_id' => $catalog->id, 'service_name' => 'Salary letter', 'status' => 'draft']);

    $contract = Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $match->id]);
    $document = EmployeeDocument::factory()->create(['company_id' => $c->id, 'employee_id' => $match->id]);
    $job = Job::factory()->create(['company_id' => $c->id, 'title' => 'Rania Coordinator', 'unit_id' => null]);
    Job::factory()->create(['company_id' => $other->id, 'title' => 'Rania Foreign', 'unit_id' => null]);

    rpUser($c, ['search.use', 'hr_services.requests.view', 'financial_requests.view', 'contracts.view', 'employee_documents.view']);
    $res = $this->getJson(rpUrl($c, 'search?q=rania'))->assertOk();
    $r = $res->json('data.results');

    expect(array_column($r['employee'], 'id'))->toBe([$match->id])
        ->and($r['employee_number'])->toBe([]) // 'rania' is not an employee-number prefix
        ->and(array_column($r['leave'], 'id'))->toBe([$leave->id])
        ->and(array_column($r['loan'], 'id'))->toBe([$loan->id])
        ->and(array_column($r['request'], 'id'))->toBe([$request->id])
        ->and(array_column($r['contract'], 'id'))->toBe([$contract->id])
        ->and(array_column($r['document'], 'id'))->toBe([$document->id])
        ->and(array_column($r['job'], 'id'))->toBe([$job->id])
        ->and(json_encode($r))->not->toContain((string) $foreign->employee_number);

    // Number prefix, partial match, and a term that matches nothing.
    $res = $this->getJson(rpUrl($c, 'search?q=RH-&entities[]=employee_number'))->assertOk();
    expect(array_column($res->json('data.results.employee_number'), 'id'))->toBe([$match->id]);
    $this->getJson(rpUrl($c, 'search?q=ran&entities[]=employee'))->assertOk()->assertJsonCount(1, 'data.results.employee');
    $this->getJson(rpUrl($c, 'search?q=zzzzzz'))->assertOk()->assertJsonCount(0, 'data.results.employee');
});

test('search results are limited, ordered by id and never duplicated by joins', function () {
    $c = Company::factory()->create();
    $e = rpEmployee($c, ['first_name' => 'Layla']);
    $type = LeaveType::factory()->create(['company_id' => $c->id]);
    $ids = [];
    foreach (range(1, 3) as $i) {
        $ids[] = LeaveRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $type->id])->id;
    }
    // Several organization history rows must not multiply search hits.
    $b1 = rpBranch($c);
    $b2 = rpBranch($c);
    rpMoveBranch($e, null, $b1->id, '2026-01-01');
    rpMoveBranch($e, $b1->id, $b2->id, '2026-02-01');

    rpUser($c, ['search.use']);
    $res = $this->getJson(rpUrl($c, 'search?q=layla&entities[]=leave'))->assertOk();
    expect(array_column($res->json('data.results.leave'), 'id'))->toBe($ids);
    $this->getJson(rpUrl($c, 'search?q=layla&entities[]=leave&limit=2'))->assertOk()->assertJsonCount(2, 'data.results.leave');
});

test('search is unauthenticated-safe and refuses another company route', function () {
    $c = Company::factory()->create();
    $other = Company::factory()->create();
    $this->getJson(rpUrl($c, 'search?q=anything'))->assertStatus(401);
    rpUser($c, ['search.use']);
    $this->getJson(rpUrl($other, 'search?q=anything'))->assertStatus(403);
});
