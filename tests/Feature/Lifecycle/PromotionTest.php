<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\Lifecycle\Models\LifecyclePayrollImpact;
use App\Domain\Lifecycle\Models\Promotion;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/LifecycleTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function promoPayload(int $employeeId, int $newJobId, array $overrides = []): array
{
    return $overrides + [
        'employee_id' => $employeeId,
        'new_job_id' => $newJobId,
        'new_salary' => '1400.00',
        'effective_date' => '2026-03-01',
        'reason' => 'Outstanding performance',
    ];
}

function promoDrive(Company $company, array $payload, string $to = 'draft'): int
{
    $id = test()->postJson(lcUrl($company, 'promotions'), $payload)->assertStatus(201)->json('data.id');

    if ($to !== 'draft') {
        test()->postJson(lcUrl($company, "promotions/{$id}/submit"))->assertStatus(200);
    }
    if (in_array($to, ['approved', 'executed'], true)) {
        test()->postJson(lcUrl($company, "promotions/{$id}/approve"))->assertStatus(200);
    }
    if ($to === 'executed') {
        test()->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(200);
    }

    return $id;
}

test('a promotion snapshots previous and new job, level and salary', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $oldJob = lcJob($company, 'L2');
    $newJob = lcJob($company, 'L3');
    $employee = lcEmployee($company, ['job_id' => $oldJob->id]);

    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, $newJob->id))
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.previous_job_id', $oldJob->id)
        ->assertJsonPath('data.new_job_id', $newJob->id)
        ->assertJsonPath('data.previous_level', 'L2')
        ->assertJsonPath('data.new_level', 'L3')
        ->assertJsonPath('data.previous_salary', '1000.00')
        ->assertJsonPath('data.new_salary', '1400.00')
        ->assertJsonPath('data.effective_date', '2026-03-01');

    // Nothing is applied before approval + execution.
    expect($employee->fresh()->job_id)->toBe($oldJob->id)->and($employee->fresh()->current_salary)->toBe('1000.00');
});

test('an explicit new level overrides the new job level', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $employee = lcEmployee($company, ['job_id' => lcJob($company, 'L1')->id]);

    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, lcJob($company, 'L2')->id, ['new_level' => 'Senior']))
        ->assertStatus(201)->assertJsonPath('data.new_level', 'Senior');
});

test('a promotion that changes nothing is rejected, and a salary-free promotion is allowed', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $job = lcJob($company, 'L2');
    $employee = lcEmployee($company, ['job_id' => $job->id]);

    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, $job->id, ['new_salary' => null]))
        ->assertStatus(422)->assertJsonPath('error', 'promotion_invalid');
    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, lcJob($company, 'L3')->id, ['new_salary' => '1000.00']))
        ->assertStatus(422)->assertJsonPath('error', 'promotion_invalid');
    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, lcJob($company, 'L3')->id, ['new_salary' => null]))
        ->assertStatus(201)->assertJsonPath('data.new_salary', null);
});

test('execution applies job and salary, records organization history and the promotion becomes level/salary history', function () {
    $company = Company::factory()->create();
    $actor = lcUser($company, lcPromotionPermissions());
    $oldJob = lcJob($company, 'L2');
    $newJob = lcJob($company, 'L3');
    $employee = lcEmployee($company, ['job_id' => $oldJob->id]);

    $id = promoDrive($company, promoPayload($employee->id, $newJob->id), 'approved');
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))
        ->assertStatus(200)->assertJsonPath('data.status', 'executed')->assertJsonPath('data.executed_by_user_id', $actor->id);

    $fresh = $employee->fresh();
    expect($fresh->job_id)->toBe($newJob->id)->and($fresh->current_salary)->toBe('1400.00');

    // The ONE organization-history mechanism is reused, linked to the promotion.
    $history = EmployeeOrganizationHistory::where('employee_id', $employee->id)->sole();
    expect($history->previous_job_id)->toBe($oldJob->id)
        ->and($history->new_job_id)->toBe($newJob->id)
        ->and($history->effective_date->toDateString())->toBe('2026-03-01')
        ->and($history->actor_user_id)->toBe($actor->id)
        ->and($history->source_operation_id)->toBe($id)
        ->and($history->source_operation_type)->toBe('promotion');

    $this->getJson(lcUrl($company, "promotions?employee_id={$employee->id}"))->assertJsonCount(1, 'data')->assertJsonPath('data.0.previous_level', 'L2');
});

test('a promotion without a salary changes the job only', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $newJob = lcJob($company, 'L3');
    $employee = lcEmployee($company, ['job_id' => lcJob($company, 'L2')->id]);

    promoDrive($company, promoPayload($employee->id, $newJob->id, ['new_salary' => null]), 'executed');

    expect($employee->fresh()->job_id)->toBe($newJob->id)->and($employee->fresh()->current_salary)->toBe('1000.00');
});

test('approval is required and the state machine is enforced', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);
    $newJob = lcJob($company, 'L3');

    $id = promoDrive($company, promoPayload($employee->id, $newJob->id));
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_not_approved');
    $this->postJson(lcUrl($company, "promotions/{$id}/approve"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_invalid_transition');

    $this->postJson(lcUrl($company, "promotions/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(409);
    $this->postJson(lcUrl($company, "promotions/{$id}/reject"))->assertStatus(422);
    $this->postJson(lcUrl($company, "promotions/{$id}/reject"), ['reason' => 'Not yet'])->assertStatus(200)->assertJsonPath('data.status', 'rejected');
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(409);

    expect($employee->fresh()->current_salary)->toBe('1000.00');
});

test('a promotion cannot be executed twice nor cancelled afterwards', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);
    $id = promoDrive($company, promoPayload($employee->id, lcJob($company, 'L3')->id), 'executed');

    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_already_executed');
    $this->postJson(lcUrl($company, "promotions/{$id}/cancel"))->assertStatus(409);
    expect(EmployeeOrganizationHistory::where('employee_id', $employee->id)->count())->toBe(1);
});

test('a future-dated promotion cannot be executed before its effective date', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);
    $id = promoDrive($company, promoPayload($employee->id, lcJob($company, 'L3')->id, ['effective_date' => '2026-05-01']), 'approved');

    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_effective_date_not_reached');
    $this->travelTo('2026-05-01');
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(200);
});

test('execution is refused when the job or salary changed after the promotion was requested', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $job = lcJob($company, 'L1');
    $employee = lcEmployee($company, ['job_id' => $job->id]);

    $jobChanged = promoDrive($company, promoPayload($employee->id, lcJob($company, 'L3')->id), 'approved');
    $employee->update(['job_id' => lcJob($company, 'L2')->id]);
    $this->postJson(lcUrl($company, "promotions/{$jobChanged}/execute"))->assertStatus(409)->assertJsonPath('error', 'promotion_employee_job_changed');

    $employee->update(['job_id' => $job->id]);
    $this->postJson(lcUrl($company, "promotions/{$jobChanged}/cancel"))->assertStatus(200);

    $salaryChanged = promoDrive($company, promoPayload($employee->id, lcJob($company, 'L4')->id), 'approved');
    $employee->update(['current_salary' => '1200.00']);
    $this->postJson(lcUrl($company, "promotions/{$salaryChanged}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_salary_changed_since_request');

    expect($employee->fresh()->job_id)->toBe($job->id)->and(EmployeeOrganizationHistory::where('employee_id', $employee->id)->count())->toBe(0);
});

test('a promotion salary against a closed payroll period creates a retroactive adjustment and leaves the closed payroll alone', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $employee = lcEmployee($company, ['job_id' => lcJob($company, 'L2')->id]);
    $period = lcClosedPeriod($company, $employee);
    $before = PayrollEmployeeRecord::where('payroll_period_id', $period->id)->first()->only(['base_salary_amount', 'gross_amount', 'net_amount']);

    // +400 from 16 Jan => 400 * 16/31 = 206.45
    $id = promoDrive($company, promoPayload($employee->id, lcJob($company, 'L3')->id, ['effective_date' => '2026-01-16']), 'executed');

    $adjustment = RetroactiveAdjustment::where('employee_id', $employee->id)->sole();
    expect($adjustment->amount)->toBe('206.45')->and($adjustment->direction)->toBe('addition')->and($adjustment->original_period_id)->toBe($period->id);

    $impact = LifecyclePayrollImpact::sole();
    expect($impact->source_type)->toBe('promotion')->and($impact->source_id)->toBe($id)->and($impact->retroactive_adjustment_id)->toBe($adjustment->id);

    expect(PayrollEmployeeRecord::where('payroll_period_id', $period->id)->first()->only(['base_salary_amount', 'gross_amount', 'net_amount']))->toEqual($before);
    $this->getJson(lcUrl($company, "promotions/{$id}"))->assertJsonPath('payroll_impacts.0.amount', '206.45');
});

test('a promotion without salary produces no payroll impact', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);
    lcClosedPeriod($company, $employee);

    promoDrive($company, promoPayload($employee->id, lcJob($company, 'L3')->id, ['new_salary' => null, 'effective_date' => '2026-01-16']), 'executed');

    expect(RetroactiveAdjustment::count())->toBe(0);
});

test('a period in review blocks a salary-bearing promotion and nothing is applied', function () {
    $company = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $oldJob = lcJob($company, 'L1');
    $employee = lcEmployee($company, ['job_id' => $oldJob->id]);
    $period = PayrollPeriod::factory()->inReview()->create(['company_id' => $company->id, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'period_label' => 'March 2026']);
    PayrollEmployeeRecord::factory()->create(['company_id' => $company->id, 'payroll_period_id' => $period->id, 'employee_id' => $employee->id]);

    $id = promoDrive($company, promoPayload($employee->id, lcJob($company, 'L2')->id), 'approved');
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_payroll_period_in_progress');

    // The job change was rolled back together with the failed payroll step.
    expect($employee->fresh()->job_id)->toBe($oldJob->id)
        ->and(EmployeeOrganizationHistory::where('employee_id', $employee->id)->count())->toBe(0)
        ->and(Promotion::find($id)->status->value)->toBe('approved');
});

test('an executed salary change dated later blocks executing an earlier-dated salary promotion', function () {
    $company = Company::factory()->create();
    lcUser($company, array_merge(lcPromotionPermissions(), lcSalaryPermissions()));
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);

    $promoId = promoDrive($company, promoPayload($employee->id, lcJob($company, 'L3')->id, ['new_salary' => '1400.00', 'effective_date' => '2026-02-01']), 'approved');
    $employee->update(['current_salary' => '1000.00']);

    $scId = $this->postJson(lcUrl($company, 'salary-change-requests'), [
        'change_type' => 'absolute', 'employees' => [['employee_id' => $employee->id, 'new_salary' => '1100.00']],
        'reason' => 'x', 'effective_date' => '2026-03-01',
    ])->assertStatus(201)->json('data.id');
    $this->postJson(lcUrl($company, "salary-change-requests/{$scId}/submit"));
    $this->postJson(lcUrl($company, "salary-change-requests/{$scId}/approve"));
    $this->postJson(lcUrl($company, "salary-change-requests/{$scId}/execute"))->assertStatus(200);
    // Align the snapshot so only the ordering guard can refuse.
    Promotion::whereKey($promoId)->update(['previous_salary' => '1100.00']);

    $this->postJson(lcUrl($company, "promotions/{$promoId}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_out_of_order_execution');
    expect($employee->fresh()->current_salary)->toBe('1100.00');
});

test('open salary-bearing promotion and salary change cannot overlap on the same effective date', function () {
    $company = Company::factory()->create();
    lcUser($company, array_merge(lcPromotionPermissions(), lcSalaryPermissions()));
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);

    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, lcJob($company, 'L3')->id))->assertStatus(201);

    $this->postJson(lcUrl($company, 'salary-change-requests'), [
        'change_type' => 'percentage', 'percentage' => '5', 'employees' => [['employee_id' => $employee->id]],
        'reason' => 'x', 'effective_date' => '2026-03-01',
    ])->assertStatus(409)->assertJsonPath('error', 'lifecycle_duplicate_open_operation');

    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, lcJob($company, 'L4')->id))->assertStatus(409)->assertJsonPath('error', 'lifecycle_duplicate_open_operation');
});

test('promotions are tenant-isolated', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, lcPromotionPermissions());
    $ownEmployee = lcEmployee($company, ['job_id' => lcJob($company)->id]);
    $ownJob = lcJob($company, 'L2');
    $foreignEmployee = lcEmployee($other, ['job_id' => lcJob($other)->id]);
    $foreignJob = lcJob($other, 'L9');

    $this->postJson(lcUrl($company, 'promotions'), promoPayload($foreignEmployee->id, $ownJob->id))->assertStatus(422);
    $this->postJson(lcUrl($company, 'promotions'), promoPayload($ownEmployee->id, $foreignJob->id))->assertStatus(422);

    $foreignPromotion = Promotion::create([
        'company_id' => $other->id, 'employee_id' => $foreignEmployee->id, 'new_job_id' => $foreignJob->id,
        'effective_date' => '2026-03-01', 'reason' => 'x', 'status' => 'approved',
    ]);
    $this->getJson(lcUrl($company, "promotions/{$foreignPromotion->id}"))->assertStatus(404);
    foreach (['submit', 'approve', 'cancel', 'execute'] as $action) {
        $this->postJson(lcUrl($company, "promotions/{$foreignPromotion->id}/{$action}"))->assertStatus(404);
    }
    $this->getJson(lcUrl($company, 'promotions'))->assertJsonCount(0, 'data');
    expect(Promotion::where('company_id', $company->id)->count())->toBe(0);
});

test('promotion authorization separates view, manage, approve and execute and blocks self-promotion', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);
    $newJob = lcJob($company, 'L3');

    $this->getJson(lcUrl($company, 'promotions'))->assertStatus(401);

    lcUser($company, ['promotions.view']);
    $this->getJson(lcUrl($company, 'promotions'))->assertStatus(200);
    $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, $newJob->id))->assertStatus(403);

    lcUser($company, ['promotions.manage']);
    $id = $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, $newJob->id))->assertStatus(201)->json('data.id');
    $this->postJson(lcUrl($company, "promotions/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "promotions/{$id}/approve"))->assertStatus(403);

    // The promoted employee may not approve their own promotion.
    lcUser($company, ['promotions.approve', 'promotions.execute'], $employee);
    $this->postJson(lcUrl($company, "promotions/{$id}/approve"))->assertStatus(403);

    lcUser($company, ['promotions.approve']);
    $this->postJson(lcUrl($company, "promotions/{$id}/approve"))->assertStatus(200);
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(403);

    lcUser($company, ['promotions.execute'], $employee);
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(403);

    lcUser($other, ['promotions.view', 'promotions.manage', 'promotions.approve', 'promotions.execute']);
    $this->getJson(lcUrl($company, 'promotions'))->assertStatus(403);
    $this->postJson(lcUrl($company, "promotions/{$id}/execute"))->assertStatus(403);

    expect(Promotion::find($id)->status->value)->toBe('approved');
});

test('a promotion requester cannot approve their own request even with approval permission', function () {
    $company = Company::factory()->create();
    $requester = lcUser($company, ['promotions.manage']);
    lcGrantPermission($requester, $company, 'promotions.approve');
    $employee = lcEmployee($company, ['job_id' => lcJob($company)->id]);
    $id = $this->postJson(lcUrl($company, 'promotions'), promoPayload($employee->id, lcJob($company, 'L3')->id))
        ->assertStatus(201)->json('data.id');

    $this->postJson(lcUrl($company, "promotions/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "promotions/{$id}/approve"))->assertStatus(403);
    expect(Promotion::find($id)->status->value)->toBe('submitted');
});
