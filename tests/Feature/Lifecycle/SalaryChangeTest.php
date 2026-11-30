<?php

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\LifecyclePayrollImpact;
use App\Domain\Lifecycle\Models\SalaryChange;
use App\Domain\Lifecycle\Models\SalaryChangeRequest;
use App\Domain\Organization\Models\Department;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/LifecycleTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function scPercent(Company $company, array $employeeIds, string $percentage = '10', array $overrides = []): array
{
    return $overrides + [
        'change_type' => 'percentage',
        'percentage' => $percentage,
        'employees' => array_map(fn ($id) => ['employee_id' => $id], $employeeIds),
        'reason' => 'Annual review',
        'effective_date' => '2026-03-01',
    ];
}

/** Creates a request through the API and drives it to the wanted status. */
function scDrive(Company $company, array $payload, string $to = 'draft'): int
{
    $id = test()->postJson(lcUrl($company, 'salary-change-requests'), $payload)->assertStatus(201)->json('data.id');

    foreach (['submitted' => 'submit', 'approved' => 'approve'] as $status => $action) {
        if (in_array($to, ['draft'], true)) {
            break;
        }
        test()->postJson(lcUrl($company, "salary-change-requests/{$id}/{$action}"))->assertStatus(200);
        if ($to === $status) {
            break;
        }
    }

    if ($to === 'executed') {
        test()->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(200);
    }

    return $id;
}

test('a single employee percentage change stores the old and new salary as a draft without touching the employee', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);

    $response = $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '10'))
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.change_type', 'percentage')
        ->assertJsonPath('data.effective_date', '2026-03-01')
        ->assertJsonCount(1, 'data.changes')
        ->assertJsonPath('data.changes.0.old_salary', '1000.00')
        ->assertJsonPath('data.changes.0.new_salary', '1100.00');

    expect($employee->fresh()->current_salary)->toBe('1000.00');
    expect(SalaryChangeRequest::find($response->json('data.id'))->changes)->toHaveCount(1);
});

test('percentage maths is exact and supports decreases and fractional percentages', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $a = lcEmployee($company, ['current_salary' => '3333.33']);
    $b = lcEmployee($company, ['current_salary' => '1000.00']);

    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$a->id], '7.5'))
        ->assertStatus(201)->assertJsonPath('data.changes.0.new_salary', '3583.33');
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$b->id], '-12.5'))
        ->assertStatus(201)->assertJsonPath('data.changes.0.new_salary', '875.00');
});

test('an absolute change takes the new salary per employee', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);

    $this->postJson(lcUrl($company, 'salary-change-requests'), [
        'change_type' => 'absolute',
        'employees' => [['employee_id' => $employee->id, 'new_salary' => '1750.00']],
        'reason' => 'Market adjustment',
        'effective_date' => '2026-03-01',
    ])->assertStatus(201)->assertJsonPath('data.changes.0.new_salary', '1750.00')->assertJsonPath('data.changes.0.old_salary', '1000.00');
});

test('a bulk change keeps one individually auditable row per employee', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $a = lcEmployee($company, ['current_salary' => '1000.00']);
    $b = lcEmployee($company, ['current_salary' => '2500.00']);
    $c = lcEmployee($company, ['current_salary' => '4200.50']);

    $id = scDrive($company, scPercent($company, [$a->id, $b->id, $c->id], '5'), 'executed');

    $rows = SalaryChange::where('salary_change_request_id', $id)->orderBy('employee_id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('old_salary')->all())->toBe(['1000.00', '2500.00', '4200.50'])
        ->and($rows->pluck('new_salary')->all())->toBe(['1050.00', '2625.00', '4410.53'])
        ->and($rows->pluck('status')->unique()->all())->toBe(['executed'])
        ->and($a->fresh()->current_salary)->toBe('1050.00')
        ->and($b->fresh()->current_salary)->toBe('2625.00')
        ->and($c->fresh()->current_salary)->toBe('4410.53');
});

test('a department scoped bulk change targets only eligible active employees of that department', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $department = Department::factory()->create(['company_id' => $company->id]);
    $in = lcEmployee($company, ['department_id' => $department->id]);
    lcEmployee($company, ['department_id' => $department->id, 'status' => 'inactive']);
    lcEmployee($company, ['department_id' => $department->id, 'current_salary' => null]);
    $elsewhere = lcEmployee($company);

    $response = $this->postJson(lcUrl($company, 'salary-change-requests'), [
        'change_type' => 'percentage', 'percentage' => '4', 'target_scope' => 'department',
        'department_id' => $department->id, 'reason' => 'Dept review', 'effective_date' => '2026-03-01',
    ])->assertStatus(201)->assertJsonCount(1, 'data.changes')->assertJsonPath('data.changes.0.employee_id', $in->id);

    expect($response->json('data.target_department_id'))->toBe($department->id)
        ->and(SalaryChange::where('employee_id', $elsewhere->id)->exists())->toBeFalse();
});

test('an all-eligible bulk change covers every active employee with a salary', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    lcEmployee($company);
    lcEmployee($company);
    lcEmployee($company, ['status' => 'inactive']);
    lcEmployee($company, ['current_salary' => null]);
    lcEmployee(Company::factory()->create());

    $this->postJson(lcUrl($company, 'salary-change-requests'), [
        'change_type' => 'percentage', 'percentage' => '3', 'target_scope' => 'all_eligible',
        'reason' => 'Cost of living', 'effective_date' => '2026-03-01',
    ])->assertStatus(201)->assertJsonCount(2, 'data.changes');
});

test('invalid salary input is rejected', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $noSalary = lcEmployee($company, ['current_salary' => null]);
    $inactive = lcEmployee($company, ['status' => 'inactive']);

    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '0'))->assertStatus(422);
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '-100'))->assertStatus(422);
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '10', ['reason' => '']))->assertStatus(422);
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '10', ['effective_date' => 'soon']))->assertStatus(422);
    $this->postJson(lcUrl($company, 'salary-change-requests'), ['change_type' => 'absolute', 'employees' => [['employee_id' => $employee->id]], 'reason' => 'x', 'effective_date' => '2026-03-01'])->assertStatus(422);
    $this->postJson(lcUrl($company, 'salary-change-requests'), ['change_type' => 'absolute', 'employees' => [['employee_id' => $employee->id, 'new_salary' => '1000.00']], 'reason' => 'x', 'effective_date' => '2026-03-01'])
        ->assertStatus(422)->assertJsonPath('error', 'salary_change_invalid_input');
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$noSalary->id]))->assertStatus(422)->assertJsonPath('error', 'salary_change_employee_without_salary');
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$inactive->id]))->assertStatus(409)->assertJsonPath('error', 'lifecycle_employee_not_active');
    $this->postJson(lcUrl($company, 'salary-change-requests'), [
        'change_type' => 'absolute', 'target_scope' => 'all_eligible', 'reason' => 'x', 'effective_date' => '2026-03-01',
    ])->assertStatus(422);

    expect(SalaryChangeRequest::count())->toBe(0);
});

test('the full workflow draft -> submitted -> approved -> executed applies the salary and records history', function () {
    $company = Company::factory()->create();
    $actor = lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);

    $id = $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '10'))->json('data.id');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/submit"))
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'submitted');
    $this->assertDatabaseHas('salary_change_requests', ['id' => $id, 'status' => 'submitted']);
    $this->assertDatabaseHas('salary_changes', [
        'salary_change_request_id' => $id,
        'employee_id' => $employee->id,
    ]);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"), ['reason' => 'ok'])
        ->assertStatus(200)->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decided_by_user_id', $actor->id);

    // Approval alone changes nothing.
    expect($employee->fresh()->current_salary)->toBe('1000.00');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))
        ->assertStatus(200)->assertJsonPath('data.status', 'executed')->assertJsonPath('data.executed_by_user_id', $actor->id)
        ->assertJsonPath('data.changes.0.status', 'executed');

    expect($employee->fresh()->current_salary)->toBe('1100.00');

    $this->getJson(lcUrl($company, "employees/{$employee->id}/salary-history"))
        ->assertStatus(200)->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.old_salary', '1000.00')->assertJsonPath('data.0.new_salary', '1100.00')
        ->assertJsonPath('data.0.effective_date', '2026-03-01')->assertJsonPath('data.0.salary_change_request_id', $id);
});

test('execution before approval is refused', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $draft = scDrive($company, scPercent($company, [$employee->id]));
    $submitted = scDrive($company, scPercent($company, [lcEmployee($company)->id], '5', ['effective_date' => '2026-03-02']), 'submitted');

    $this->postJson(lcUrl($company, "salary-change-requests/{$draft}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_not_approved');
    $this->postJson(lcUrl($company, "salary-change-requests/{$submitted}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_not_approved');

    expect($employee->fresh()->current_salary)->toBe('1000.00');
});

test('invalid and skipped transitions are rejected', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $id = scDrive($company, scPercent($company, [lcEmployee($company)->id]));

    // draft cannot jump to approved / rejected
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_invalid_transition');
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/reject"), ['reason' => 'no'])->assertStatus(409);

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/submit"))->assertStatus(409);

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"))->assertStatus(200);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"))->assertStatus(409);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/reject"), ['reason' => 'late'])->assertStatus(409);
});

test('rejection needs a reason, is terminal and can never be executed', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $id = scDrive($company, scPercent($company, [$employee->id]), 'submitted');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/reject"))->assertStatus(422);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/reject"), ['reason' => 'Out of budget'])
        ->assertStatus(200)->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_reason', 'Out of budget');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(409);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/submit"))->assertStatus(409);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/cancel"))->assertStatus(409);

    expect($employee->fresh()->current_salary)->toBe('1000.00');
});

test('cancel is allowed before execution but not after, and cancel never deletes the request', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $id = scDrive($company, scPercent($company, [lcEmployee($company)->id]), 'approved');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/cancel"))->assertStatus(200)->assertJsonPath('data.status', 'cancelled');
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(409);
    expect(SalaryChangeRequest::find($id))->not->toBeNull()->and(SalaryChange::where('salary_change_request_id', $id)->count())->toBe(1);

    $done = scDrive($company, scPercent($company, [lcEmployee($company)->id]), 'executed');
    $this->postJson(lcUrl($company, "salary-change-requests/{$done}/cancel"))->assertStatus(409);
});

test('an executed request cannot be executed twice and the salary changes only once', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $id = scDrive($company, scPercent($company, [$employee->id], '10'), 'executed');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_already_executed');

    expect($employee->fresh()->current_salary)->toBe('1100.00');
});

test('a future effective date can be approved but not executed until it is reached', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $id = scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-04-01']), 'approved');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_effective_date_not_reached');
    expect($employee->fresh()->current_salary)->toBe('1000.00');

    $this->travelTo('2026-04-01');
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(200);
    expect($employee->fresh()->current_salary)->toBe('1100.00');
});

test('a bulk execution is all-or-nothing when one employee\'s salary changed since the request', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $a = lcEmployee($company);
    $b = lcEmployee($company);
    $id = scDrive($company, scPercent($company, [$a->id, $b->id], '10'), 'approved');

    $b->update(['current_salary' => '1300.00']); // changed behind the request's back

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_salary_changed_since_request');

    expect($a->fresh()->current_salary)->toBe('1000.00')
        ->and($b->fresh()->current_salary)->toBe('1300.00')
        ->and(SalaryChangeRequest::find($id)->status->value)->toBe('approved')
        ->and(SalaryChange::where('salary_change_request_id', $id)->where('status', 'executed')->count())->toBe(0);
});

test('a second open operation for the same employee and effective date is refused, another date is allowed', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);

    $first = $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id]))->assertStatus(201)->json('data.id');
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '12'))->assertStatus(409)->assertJsonPath('error', 'lifecycle_duplicate_open_operation');
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '12', ['effective_date' => '2026-03-10']))->assertStatus(201);

    // Once the first is cancelled the slot is free again.
    $this->postJson(lcUrl($company, "salary-change-requests/{$first}/cancel"))->assertStatus(200);
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '12'))->assertStatus(201);
});

test('executing an earlier-dated change after a later one was executed is refused so history is not rewritten', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);

    $earlier = scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-02-01']), 'approved');
    $later = scDrive($company, scPercent($company, [$employee->id], '5', ['effective_date' => '2026-03-01']), 'approved');

    $this->postJson(lcUrl($company, "salary-change-requests/{$later}/execute"))->assertStatus(200);
    expect($employee->fresh()->current_salary)->toBe('1050.00');

    // 'earlier' was snapshotted against 1000.00, which is also now stale; either guard must stop it.
    $this->postJson(lcUrl($company, "salary-change-requests/{$earlier}/execute"))->assertStatus(409);
    expect($employee->fresh()->current_salary)->toBe('1050.00');
});

test('out-of-order execution is refused even when the salary snapshot still matches', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);

    $later = scDrive($company, scPercent($company, [$employee->id], '5', ['effective_date' => '2026-03-01']), 'executed');
    // Create the earlier-dated request on top of the NEW salary so the snapshot matches.
    $earlier = scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-02-01']), 'approved');

    $this->postJson(lcUrl($company, "salary-change-requests/{$earlier}/execute"))
        ->assertStatus(409)->assertJsonPath('error', 'lifecycle_out_of_order_execution');
    expect($employee->fresh()->current_salary)->toBe('1050.00')->and($later)->toBeInt();
});

test('a closed payroll period is never modified: the impact becomes a retroactive adjustment for the affected share of the period', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $period = lcClosedPeriod($company, $employee); // 1-31 Jan 2026, closed
    $before = PayrollEmployeeRecord::where('payroll_period_id', $period->id)->first()->only(['base_salary_amount', 'gross_amount', 'net_amount']);

    // +10% effective 16 Jan => 16 of 31 days affected: 100.00 * 16/31 = 51.61
    $id = scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-01-16']), 'approved');
    $response = $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(200);

    $adjustment = RetroactiveAdjustment::where('employee_id', $employee->id)->sole();
    expect($adjustment->amount)->toBe('51.61')
        ->and($adjustment->direction)->toBe('addition')
        ->and($adjustment->original_period_id)->toBe($period->id)
        ->and($adjustment->source_type)->toBe(LifecyclePayrollImpact::RETROACTIVE_SOURCE_TYPE)
        ->and($adjustment->status->value)->toBe('pending')
        ->and($adjustment->currency)->toBe('USD');

    // Closed payroll is untouched.
    $after = PayrollEmployeeRecord::where('payroll_period_id', $period->id)->first()->only(['base_salary_amount', 'gross_amount', 'net_amount']);
    expect($after)->toEqual($before)->and($period->fresh()->status->value)->toBe('closed');

    // Impact trace is exposed on the request and linked to the adjustment and the source row.
    $impact = LifecyclePayrollImpact::sole();
    expect($impact->retroactive_adjustment_id)->toBe($adjustment->id)
        ->and($impact->payroll_period_id)->toBe($period->id)
        ->and($adjustment->source_id)->toBe($impact->id)
        ->and($impact->source_id)->toBe(SalaryChange::where('salary_change_request_id', $id)->value('id'));
    $response->assertJsonPath('payroll_impacts.0.amount', '51.61')->assertJsonPath('payroll_impacts.0.direction', 'addition');
});

test('a salary decrease against a closed period produces a deduction', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    lcClosedPeriod($company, $employee);

    scDrive($company, scPercent($company, [$employee->id], '-10', ['effective_date' => '2026-01-01']), 'executed');

    $adjustment = RetroactiveAdjustment::where('employee_id', $employee->id)->sole();
    expect($adjustment->amount)->toBe('100.00')->and($adjustment->direction)->toBe('deduction');
});

test('every closed period overlapping the effective date gets its own adjustment, other periods are ignored', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $jan = lcClosedPeriod($company, $employee, '2026-01-01', '2026-01-31', 'January 2026');
    $feb = lcClosedPeriod($company, $employee, '2026-02-01', '2026-02-28', 'February 2026');
    lcClosedPeriod($company, $employee, '2025-12-01', '2025-12-31', 'December 2025'); // ended before the effective date

    scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-01-16']), 'executed');

    $adjustments = RetroactiveAdjustment::where('employee_id', $employee->id)->orderBy('original_period_id')->get();
    expect($adjustments)->toHaveCount(2)
        ->and($adjustments->pluck('original_period_id')->all())->toBe([$jan->id, $feb->id])
        ->and($adjustments->pluck('amount')->all())->toBe(['51.61', '100.00'])
        ->and(LifecyclePayrollImpact::count())->toBe(2);
});

test('a closed period that does not contain the employee produces no adjustment', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $other = lcEmployee($company);
    lcClosedPeriod($company, $other);

    scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-01-01']), 'executed');

    expect(RetroactiveAdjustment::count())->toBe(0)->and($employee->fresh()->current_salary)->toBe('1100.00');
});

test('a bulk change creates individual retroactive adjustments per employee', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $a = lcEmployee($company, ['current_salary' => '1000.00']);
    $b = lcEmployee($company, ['current_salary' => '2000.00']);
    $period = lcClosedPeriod($company, $a);
    PayrollEmployeeRecord::factory()->calculated()->create([
        'company_id' => $company->id, 'payroll_period_id' => $period->id, 'employee_id' => $b->id,
        'currency' => 'USD', 'base_salary_amount' => '2000.00', 'gross_amount' => '2000.00', 'net_amount' => '2000.00',
    ]);

    scDrive($company, scPercent($company, [$a->id, $b->id], '10', ['effective_date' => '2026-01-01']), 'executed');

    expect(RetroactiveAdjustment::where('employee_id', $a->id)->sole()->amount)->toBe('100.00')
        ->and(RetroactiveAdjustment::where('employee_id', $b->id)->sole()->amount)->toBe('200.00');
});

test('open payroll periods need no adjustment: they pick the new salary up on recalculation', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $period = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'period_label' => 'March 2026']);
    PayrollEmployeeRecord::factory()->create(['company_id' => $company->id, 'payroll_period_id' => $period->id, 'employee_id' => $employee->id]);

    scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-03-01']), 'executed');

    expect(RetroactiveAdjustment::count())->toBe(0)->and($employee->fresh()->current_salary)->toBe('1100.00');
});

test('a period in review/approved blocks execution so the impact is never silently lost, and nothing is applied', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);
    $period = PayrollPeriod::factory()->inReview()->create(['company_id' => $company->id, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'period_label' => 'March 2026']);
    PayrollEmployeeRecord::factory()->create(['company_id' => $company->id, 'payroll_period_id' => $period->id, 'employee_id' => $employee->id]);

    $id = scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-03-01']), 'approved');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_payroll_period_in_progress');

    expect($employee->fresh()->current_salary)->toBe('1000.00')
        ->and(SalaryChangeRequest::find($id)->status->value)->toBe('approved')
        ->and(SalaryChange::where('salary_change_request_id', $id)->value('status'))->toBe('pending');
});

test('a missing exchange rate for a closed period rolls the whole execution back', function () {
    $company = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company, ['salary_currency' => 'EUR']);
    lcClosedPeriod($company, $employee); // USD period, no EUR->USD rate

    $id = scDrive($company, scPercent($company, [$employee->id], '10', ['effective_date' => '2026-01-01']), 'approved');

    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(422)->assertJsonPath('error', 'lifecycle_payroll_impact_failed');

    expect($employee->fresh()->current_salary)->toBe('1000.00')
        ->and(RetroactiveAdjustment::count())->toBe(0)
        ->and(SalaryChangeRequest::find($id)->status->value)->toBe('approved');
});

test('salary change requests are tenant-isolated', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $own = lcEmployee($company);
    $foreign = lcEmployee($other);
    $foreignDepartment = Department::factory()->create(['company_id' => $other->id]);

    // Foreign employee anywhere in the list -> nothing is created.
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$own->id, $foreign->id]))->assertStatus(422);
    $this->postJson(lcUrl($company, 'salary-change-requests'), [
        'change_type' => 'percentage', 'percentage' => '5', 'target_scope' => 'department', 'department_id' => $foreignDepartment->id,
        'reason' => 'x', 'effective_date' => '2026-03-01',
    ])->assertStatus(422);
    expect(SalaryChangeRequest::count())->toBe(0);

    // A foreign request cannot be read, transitioned, executed or listed.
    $foreignRequest = SalaryChangeRequest::create([
        'company_id' => $other->id, 'change_type' => 'percentage', 'percentage' => '5', 'target_scope' => 'employees',
        'reason' => 'x', 'effective_date' => '2026-03-01', 'status' => 'approved',
    ]);
    $this->getJson(lcUrl($company, "salary-change-requests/{$foreignRequest->id}"))->assertStatus(404);
    foreach (['submit', 'approve', 'cancel', 'execute'] as $action) {
        $this->postJson(lcUrl($company, "salary-change-requests/{$foreignRequest->id}/{$action}"))->assertStatus(404);
    }
    $this->getJson(lcUrl($company, 'salary-change-requests'))->assertJsonCount(0, 'data');
    $this->getJson(lcUrl($company, "employees/{$foreign->id}/salary-history"))->assertStatus(404);
});

test('salary change authorization separates view, manage, approve and execute', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = lcEmployee($company);

    $this->getJson(lcUrl($company, 'salary-change-requests'))->assertStatus(401);

    lcUser($company, ['salary_changes.view']);
    $this->getJson(lcUrl($company, 'salary-change-requests'))->assertStatus(200);
    $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id]))->assertStatus(403);

    lcUser($company, ['salary_changes.manage']);
    $id = $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id]))->assertStatus(201)->json('data.id');
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"))->assertStatus(403);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(403);

    lcUser($company, ['salary_changes.approve']);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"))->assertStatus(200);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(403);

    lcUser($other, lcSalaryPermissions());
    $this->getJson(lcUrl($company, 'salary-change-requests'))->assertStatus(403);
    $this->getJson(lcUrl($company, "salary-change-requests/{$id}"))->assertStatus(404 === 404 ? 403 : 403);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(403);

    expect($employee->fresh()->current_salary)->toBe('1000.00');
});

test('an employee included in a salary change cannot approve or execute it', function () {
    $company = Company::factory()->create();
    lcUser($company, ['salary_changes.manage']);
    $subject = lcEmployee($company);
    $colleague = lcEmployee($company);
    $id = scDrive($company, scPercent($company, [$subject->id, $colleague->id]), 'submitted');

    lcUser($company, ['salary_changes.approve', 'salary_changes.execute'], $subject);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"))->assertStatus(403);

    lcUser($company, ['salary_changes.approve', 'salary_changes.execute']);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/approve"))->assertStatus(200);

    lcUser($company, ['salary_changes.execute'], $subject);
    $this->postJson(lcUrl($company, "salary-change-requests/{$id}/execute"))->assertStatus(403);

    expect($subject->fresh()->current_salary)->toBe('1000.00');
});

test('a client-supplied company id never moves a salary change into another company', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, lcSalaryPermissions());
    $employee = lcEmployee($company);

    $id = $this->postJson(lcUrl($company, 'salary-change-requests'), scPercent($company, [$employee->id], '10', ['company_id' => $other->id]))->assertStatus(201)->json('data.id');

    expect(SalaryChangeRequest::find($id)->company_id)->toBe($company->id)->and(SalaryChange::where('salary_change_request_id', $id)->value('company_id'))->toBe($company->id);
});
