<?php

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Termination\Models\TerminationCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../Reporting/ReportingTestHelpers.php';
require_once __DIR__.'/../Termination/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

/** One employee with a record in every module that the Reporting/Search layer reads. */
function ciWorld(Company $c, string $firstName): array
{
    $branch = rpBranch($c);
    $e = rpEmployee($c, ['first_name' => $firstName, 'last_name' => 'Integration', 'branch_id' => $branch->id]);
    rpMoveBranch($e, null, $branch->id, '2026-01-01');
    $leaveType = LeaveType::factory()->create(['company_id' => $c->id]);
    $loanType = FinancialRequestType::factory()->create(['company_id' => $c->id]);

    return [
        'employee' => $e, 'branch' => $branch,
        'contract' => Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'end_date' => '2026-03-20']),
        'document' => EmployeeDocument::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'expiry_date' => '2026-03-31']),
        'leave' => LeaveRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $leaveType->id]),
        'loan' => FinancialRequest::factory()->create([
            'company_id' => $c->id, 'employee_id' => $e->id, 'financial_request_type_id' => $loanType->id,
            'requested_by_user_id' => User::factory()->create(['company_id' => $c->id])->id,
        ]),
        'termination' => TerminationCase::withoutGlobalScopes()->create([
            'company_id' => $c->id, 'employee_id' => $e->id, 'termination_reason_id' => tmReason($c)->id, 'status' => 'draft',
            'request_date' => '2026-02-01', 'effective_date' => '2026-03-15', 'open_employee_key' => $e->id,
        ]),
    ];
}

test('every module record of an employee is visible to reports and search of its own company only', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    $wa = ciWorld($a, 'Alpha');
    $wb = ciWorld($b, 'Alpha'); // same name on purpose: only the company boundary may separate them

    $perms = ['reports.view', 'search.use', 'terminations.view', 'contracts.view', 'employee_documents.view',
        'financial_requests.view', 'hr_services.requests.view'];
    rpUser($a, $perms);

    $count = fn (string $path, string $key) => $this->getJson(rpUrl($a, $path))->assertOk()->json($key);
    expect($count('reports/terminations?'.RP_Q, 'totals.0.cases'))->toBe(1)
        ->and(array_column($this->getJson(rpUrl($a, 'reports/terminations?'.RP_Q))->json('data'), 'employee_id'))->toBe([$wa['employee']->id])
        ->and($count('reports/contracts?'.RP_Q, 'totals.0.contracts'))->toBe(1)
        ->and($count('reports/documents?'.RP_Q, 'totals.0.documents'))->toBe(1)
        ->and($count('reports/employees?to=2026-03-31', 'totals.0.records'))->toBe(1);

    $r = $this->getJson(rpUrl($a, 'search?q=alpha'))->assertOk()->json('data.results');
    expect(array_column($r['employee'], 'id'))->toBe([$wa['employee']->id])
        ->and(array_column($r['leave'], 'id'))->toBe([$wa['leave']->id])
        ->and(array_column($r['loan'], 'id'))->toBe([$wa['loan']->id])
        ->and(array_column($r['contract'], 'id'))->toBe([$wa['contract']->id])
        ->and(array_column($r['document'], 'id'))->toBe([$wa['document']->id]);

    // The other company's identical-looking world is unreachable for A, by route and by id.
    $this->getJson(rpUrl($b, 'reports/terminations?'.RP_Q))->assertStatus(403);
    $this->getJson(rpUrl($a, 'reports/terminations?'.RP_Q.'&employee_id='.$wb['employee']->id))->assertOk()->assertJsonPath('data', []);
    $this->getJson("/api/companies/{$a->id}/employees/{$wb['employee']->id}")->assertStatus(404);
});

test('a state change in one module is reflected by the reports reading it', function () {
    $c = Company::factory()->create();
    $w = ciWorld($c, 'Beta');
    rpUser($c, ['reports.view', 'terminations.view']);

    $status = fn () => collect($this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q))->assertOk()->json('totals'))->pluck('cases', 'status')->all();
    expect($status())->toBe(['draft' => 1]);

    $w['termination']->forceFill(['status' => 'closed', 'open_employee_key' => null])->save();
    expect($status())->toBe(['closed' => 1]);

    // Effective-dated organization history: a report filtered by branch follows the move, not today's column.
    $other = rpBranch($c);
    rpMoveBranch($w['employee'], $w['branch']->id, $other->id, '2026-03-20');
    $ids = fn (int $branchId) => array_column($this->getJson(rpUrl($c, 'reports/terminations?'.RP_Q.'&branch_id='.$branchId))->json('data'), 'employee_id');
    expect($ids($w['branch']->id))->toBe([$w['employee']->id]); // on 2026-03-15 the employee was still in the first branch
});
