<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\Lifecycle\Models\TransferRequest;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Section;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/LifecycleTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function trPayload(int $employeeId, array $overrides = []): array
{
    return $overrides + ['employee_id' => $employeeId, 'effective_date' => '2026-03-01', 'reason' => 'Business need'];
}

function trDrive(Company $company, array $payload, string $to = 'draft'): int
{
    $id = test()->postJson(lcUrl($company, 'transfer-requests'), $payload)->assertStatus(201)->json('data.id');

    if ($to !== 'draft') {
        test()->postJson(lcUrl($company, "transfer-requests/{$id}/submit"))->assertStatus(200);
    }
    if (in_array($to, ['approved', 'executed'], true)) {
        test()->postJson(lcUrl($company, "transfer-requests/{$id}/approve"))->assertStatus(200);
    }
    if ($to === 'executed') {
        test()->postJson(lcUrl($company, "transfer-requests/{$id}/execute"))->assertStatus(200);
    }

    return $id;
}

function trOrg(Company $company): array
{
    $branch = Branch::factory()->for($company)->create();
    $department = Department::factory()->for($company)->create(['branch_id' => $branch->id]);
    $section = Section::factory()->for($company)->create(['department_id' => $department->id]);

    return [$branch, $department, $section];
}

test('a transfer request snapshots previous values and records only the changed dimensions', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    [$oldBranch] = trOrg($company);
    [$newBranch] = trOrg($company);
    $employee = lcEmployee($company, ['branch_id' => $oldBranch->id]);

    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($employee->id, ['new_branch_id' => $newBranch->id]))
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.previous_branch_id', $oldBranch->id)
        ->assertJsonPath('data.new_branch_id', $newBranch->id)
        ->assertJsonPath('data.new_department_id', null)
        ->assertJsonPath('data.effective_date', '2026-03-01');

    expect($employee->fresh()->branch_id)->toBe($oldBranch->id);
});

test('a transfer must change at least one dimension; naming the current value is not a change', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    [$branch] = trOrg($company);
    $employee = lcEmployee($company, ['branch_id' => $branch->id]);

    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($employee->id))->assertStatus(422)->assertJsonPath('error', 'transfer_no_changes');
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($employee->id, ['new_branch_id' => $branch->id]))->assertStatus(422)->assertJsonPath('error', 'transfer_no_changes');
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($employee->id, ['new_branch_id' => $branch->id, 'new_job_id' => lcJob($company)->id]))->assertStatus(201);
});

test('execution transfers branch, department, section, job and manager together and writes one history row', function () {
    $company = Company::factory()->create();
    $actor = lcUser($company, lcTransferPermissions());
    [$oldBranch, $oldDepartment, $oldSection] = trOrg($company);
    [$newBranch, $newDepartment, $newSection] = trOrg($company);
    $oldJob = lcJob($company);
    $newJob = lcJob($company);
    $oldManager = lcEmployee($company);
    $newManager = lcEmployee($company);
    $employee = lcEmployee($company, [
        'branch_id' => $oldBranch->id, 'department_id' => $oldDepartment->id, 'section_id' => $oldSection->id,
        'job_id' => $oldJob->id, 'manager_id' => $oldManager->id,
    ]);

    $id = trDrive($company, trPayload($employee->id, [
        'new_branch_id' => $newBranch->id, 'new_department_id' => $newDepartment->id, 'new_section_id' => $newSection->id,
        'new_job_id' => $newJob->id, 'new_manager_id' => $newManager->id,
    ]), 'executed');

    $fresh = $employee->fresh();
    expect($fresh->branch_id)->toBe($newBranch->id)->and($fresh->department_id)->toBe($newDepartment->id)
        ->and($fresh->section_id)->toBe($newSection->id)->and($fresh->job_id)->toBe($newJob->id)->and($fresh->manager_id)->toBe($newManager->id);

    $history = EmployeeOrganizationHistory::where('employee_id', $employee->id)->sole();
    expect($history->previous_branch_id)->toBe($oldBranch->id)->and($history->new_branch_id)->toBe($newBranch->id)
        ->and($history->previous_department_id)->toBe($oldDepartment->id)->and($history->new_department_id)->toBe($newDepartment->id)
        ->and($history->previous_section_id)->toBe($oldSection->id)->and($history->new_section_id)->toBe($newSection->id)
        ->and($history->previous_job_id)->toBe($oldJob->id)->and($history->new_job_id)->toBe($newJob->id)
        ->and($history->previous_manager_id)->toBe($oldManager->id)->and($history->new_manager_id)->toBe($newManager->id)
        ->and($history->effective_date->toDateString())->toBe('2026-03-01')
        ->and($history->actor_user_id)->toBe($actor->id)
        ->and($history->source_operation_id)->toBe($id)
        ->and($history->source_operation_type)->toBe('transfer_request');

    $this->getJson(lcUrl($company, "transfer-requests/{$id}"))->assertJsonPath('data.status', 'executed');
});

test('each dimension can be transferred on its own', function (string $dimension) {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    $employee = lcEmployee($company);

    $target = match ($dimension) {
        'branch' => Branch::factory()->for($company)->create(),
        'department' => Department::factory()->for($company)->create(),
        'section' => Section::factory()->for($company)->create(['department_id' => Department::factory()->for($company)->create()->id]),
        'job' => lcJob($company),
        'manager' => lcEmployee($company),
    };

    trDrive($company, trPayload($employee->id, ["new_{$dimension}_id" => $target->id]), 'executed');

    expect($employee->fresh()->{"{$dimension}_id"})->toBe($target->id);
    $history = EmployeeOrganizationHistory::where('employee_id', $employee->id)->sole();
    expect($history->{"new_{$dimension}_id"})->toBe($target->id);
})->with(['branch', 'department', 'section', 'job', 'manager']);

test('approval is required before execution and invalid transitions are refused', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    [$branch] = trOrg($company);
    $employee = lcEmployee($company);

    $id = trDrive($company, trPayload($employee->id, ['new_branch_id' => $branch->id]));
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_not_approved');
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/approve"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_invalid_transition');
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/execute"))->assertStatus(409);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/reject"))->assertStatus(422);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/reject"), ['reason' => 'No'])->assertStatus(200);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/execute"))->assertStatus(409);

    expect($employee->fresh()->branch_id)->toBeNull()->and(EmployeeOrganizationHistory::where('employee_id', $employee->id)->count())->toBe(0);
});

test('a transfer cannot be executed twice, cancelled after execution, or executed before its effective date', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    [$branch] = trOrg($company);
    $employee = lcEmployee($company);

    $done = trDrive($company, trPayload($employee->id, ['new_branch_id' => $branch->id]), 'executed');
    $this->postJson(lcUrl($company, "transfer-requests/{$done}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_already_executed');
    $this->postJson(lcUrl($company, "transfer-requests/{$done}/cancel"))->assertStatus(409);
    expect(EmployeeOrganizationHistory::where('employee_id', $employee->id)->count())->toBe(1);

    $future = trDrive($company, trPayload($employee->id, ['new_job_id' => lcJob($company)->id, 'effective_date' => '2026-06-01']), 'approved');
    $this->postJson(lcUrl($company, "transfer-requests/{$future}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_effective_date_not_reached');
    $this->travelTo('2026-06-01');
    $this->postJson(lcUrl($company, "transfer-requests/{$future}/execute"))->assertStatus(200);
});

test('execution is refused when the employee organization changed after the request (conflict detection)', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    [$oldBranch] = trOrg($company);
    [$newBranch] = trOrg($company);
    [$otherBranch] = trOrg($company);
    $employee = lcEmployee($company, ['branch_id' => $oldBranch->id]);

    $id = trDrive($company, trPayload($employee->id, ['new_branch_id' => $newBranch->id]), 'approved');
    $employee->update(['branch_id' => $otherBranch->id]);

    $this->postJson(lcUrl($company, "transfer-requests/{$id}/execute"))->assertStatus(409)->assertJsonPath('error', 'transfer_employee_changed');
    expect($employee->fresh()->branch_id)->toBe($otherBranch->id)->and(TransferRequest::find($id)->status->value)->toBe('approved');
});

test('a back-dated transfer before an already recorded change is refused so history is not rewritten', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    $employee = lcEmployee($company);

    trDrive($company, trPayload($employee->id, ['new_branch_id' => Branch::factory()->for($company)->create()->id, 'effective_date' => '2026-03-10']), 'executed');

    $earlier = trDrive($company, trPayload($employee->id, ['new_job_id' => lcJob($company)->id, 'effective_date' => '2026-02-01']), 'approved');
    $this->postJson(lcUrl($company, "transfer-requests/{$earlier}/execute"))->assertStatus(409)->assertJsonPath('error', 'lifecycle_organization_history_out_of_order');

    expect(EmployeeOrganizationHistory::where('employee_id', $employee->id)->count())->toBe(1);
});

test('manager transfer rejects self-management and circular reporting chains', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    $boss = lcEmployee($company);
    $middle = lcEmployee($company, ['manager_id' => $boss->id]);
    $junior = lcEmployee($company, ['manager_id' => $middle->id]);

    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($middle->id, ['new_manager_id' => $middle->id]))->assertStatus(422)->assertJsonPath('error', 'transfer_self_manager');
    // boss -> junior would make boss report to their own (indirect) report.
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($boss->id, ['new_manager_id' => $junior->id]))->assertStatus(422)->assertJsonPath('error', 'transfer_manager_cycle');
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($junior->id, ['new_manager_id' => $boss->id]))->assertStatus(201);
});

test('the organization as of a date is derived from history, covering a mid-month transfer', function () {
    $company = Company::factory()->create();
    lcUser($company, array_merge(lcTransferPermissions(), ['employees.view']));
    [$branchA] = trOrg($company);
    [$branchB] = trOrg($company);
    $jobA = lcJob($company);
    $jobB = lcJob($company);
    $employee = lcEmployee($company, ['branch_id' => $branchA->id, 'job_id' => $jobA->id]);

    // Transfer effective 16 March (mid-month), executed on the 17th.
    $this->travelTo('2026-03-17');
    trDrive($company, trPayload($employee->id, ['new_branch_id' => $branchB->id, 'new_job_id' => $jobB->id, 'effective_date' => '2026-03-16']), 'executed');

    $asOf = fn (string $date) => $this->getJson(lcUrl($company, "employees/{$employee->id}/organization-as-of?date={$date}"))->assertStatus(200);

    $asOf('2026-03-15')->assertJsonPath('data.branch_id', $branchA->id)->assertJsonPath('data.job_id', $jobA->id);
    $asOf('2026-03-16')->assertJsonPath('data.branch_id', $branchB->id)->assertJsonPath('data.job_id', $jobB->id);
    $asOf('2026-03-31')->assertJsonPath('data.branch_id', $branchB->id);
    $asOf('2025-01-01')->assertJsonPath('data.branch_id', $branchA->id)->assertJsonPath('data.as_of', '2025-01-01');
});

test('as-of replays several transfers in order and falls back to the current snapshot when there is no history', function () {
    $company = Company::factory()->create();
    lcUser($company, array_merge(lcTransferPermissions(), ['employees.view']));
    $untouched = lcEmployee($company);
    $employee = lcEmployee($company);
    $m1 = lcEmployee($company);
    $m2 = lcEmployee($company);

    $this->travelTo('2026-02-20');
    trDrive($company, trPayload($employee->id, ['new_manager_id' => $m1->id, 'effective_date' => '2026-02-10']), 'executed');
    $this->travelTo('2026-03-20');
    trDrive($company, trPayload($employee->id, ['new_manager_id' => $m2->id, 'effective_date' => '2026-03-05']), 'executed');

    $as = fn (int $id, string $d) => $this->getJson(lcUrl($company, "employees/{$id}/organization-as-of?date={$d}"))->assertStatus(200)->json('data.manager_id');
    expect($as($employee->id, '2026-02-01'))->toBeNull()
        ->and($as($employee->id, '2026-02-15'))->toBe($m1->id)
        ->and($as($employee->id, '2026-03-10'))->toBe($m2->id)
        ->and($as($untouched->id, '2026-03-10'))->toBeNull();
});

test('a mid-month transfer leaves payroll records and closed periods untouched and creates no adjustment', function () {
    $company = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    $employee = lcEmployee($company);
    $period = lcClosedPeriod($company, $employee);
    $before = PayrollEmployeeRecord::where('payroll_period_id', $period->id)->first()->only(['base_salary_amount', 'gross_amount', 'net_amount', 'status']);

    trDrive($company, trPayload($employee->id, ['new_branch_id' => Branch::factory()->for($company)->create()->id, 'effective_date' => '2026-01-16']), 'executed');

    expect(PayrollEmployeeRecord::where('payroll_period_id', $period->id)->first()->only(['base_salary_amount', 'gross_amount', 'net_amount', 'status']))->toEqual($before)
        ->and($period->fresh()->status->value)->toBe('closed')
        ->and(RetroactiveAdjustment::count())->toBe(0)
        ->and($employee->fresh()->current_salary)->toBe('1000.00');

    // The payroll side can still reconstruct the organization it should report for the period.
    $this->getJson(lcUrl($company, "employees/{$employee->id}/organization-as-of?date=2026-01-10"))->assertJsonPath('data.branch_id', null);
});

test('the Phase 5 history endpoint and immediate transfer keep working and carry no source operation', function () {
    $company = Company::factory()->create();
    lcUser($company, array_merge(lcTransferPermissions(), ['employees.manage', 'employees.view', 'employees.transfer', 'employees.organization_history.view']));
    [$a] = trOrg($company);
    [$b] = trOrg($company);
    $employee = lcEmployee($company, ['branch_id' => $a->id]);

    $this->postJson(lcUrl($company, "employees/{$employee->id}/transfer"), ['branch_id' => $b->id, 'effective_date' => '2026-03-01', 'reason' => 'direct'])->assertStatus(200);

    $row = EmployeeOrganizationHistory::where('employee_id', $employee->id)->sole();
    expect($row->source_operation_id)->toBeNull()->and($row->source_operation_type)->toBeNull();
});

test('transfer requests are tenant-isolated', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, lcTransferPermissions());
    [$ownBranch] = trOrg($company);
    [$foreignBranch] = trOrg($other);
    $own = lcEmployee($company);
    $foreign = lcEmployee($other);
    $foreignManager = lcEmployee($other);

    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($foreign->id, ['new_branch_id' => $ownBranch->id]))->assertStatus(422);
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($own->id, ['new_branch_id' => $foreignBranch->id]))->assertStatus(422);
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($own->id, ['new_manager_id' => $foreignManager->id]))->assertStatus(422);
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($own->id, ['new_job_id' => lcJob($other)->id]))->assertStatus(422);

    $foreignRequest = TransferRequest::create([
        'company_id' => $other->id, 'employee_id' => $foreign->id, 'new_branch_id' => $foreignBranch->id,
        'effective_date' => '2026-03-01', 'reason' => 'x', 'status' => 'approved',
    ]);
    $this->getJson(lcUrl($company, "transfer-requests/{$foreignRequest->id}"))->assertStatus(404);
    foreach (['submit', 'approve', 'cancel', 'execute'] as $action) {
        $this->postJson(lcUrl($company, "transfer-requests/{$foreignRequest->id}/{$action}"))->assertStatus(404);
    }
    $this->getJson(lcUrl($company, "employees/{$foreign->id}/organization-as-of?date=2026-03-01"))->assertStatus(404);
    $this->getJson(lcUrl($company, 'transfer-requests'))->assertJsonCount(0, 'data');
    expect(TransferRequest::where('company_id', $company->id)->count())->toBe(0);
});

test('transfer authorization separates view, manage, approve and execute and blocks self-transfer approval', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    [$branch] = trOrg($company);
    $employee = lcEmployee($company);

    $this->getJson(lcUrl($company, 'transfer-requests'))->assertStatus(401);

    lcUser($company, ['transfers.view']);
    $this->getJson(lcUrl($company, 'transfer-requests'))->assertStatus(200);
    $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($employee->id, ['new_branch_id' => $branch->id]))->assertStatus(403);

    lcUser($company, ['transfers.manage']);
    $id = $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($employee->id, ['new_branch_id' => $branch->id]))->assertStatus(201)->json('data.id');
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/approve"))->assertStatus(403);

    lcUser($company, ['transfers.approve', 'transfers.execute'], $employee);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/approve"))->assertStatus(403);

    lcUser($company, ['transfers.approve']);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/approve"))->assertStatus(200);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/execute"))->assertStatus(403);

    lcUser($other, ['transfers.view', 'transfers.manage', 'transfers.approve', 'transfers.execute']);
    $this->getJson(lcUrl($company, 'transfer-requests'))->assertStatus(403);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/execute"))->assertStatus(403);

    expect($employee->fresh()->branch_id)->toBeNull();
});

test('a transfer requester cannot approve their own request even with approval permission', function () {
    $company = Company::factory()->create();
    $requester = lcUser($company, ['transfers.manage']);
    lcGrantPermission($requester, $company, 'transfers.approve');
    [$branch] = trOrg($company);
    $employee = lcEmployee($company);
    $id = $this->postJson(lcUrl($company, 'transfer-requests'), trPayload($employee->id, ['new_branch_id' => $branch->id]))
        ->assertStatus(201)->json('data.id');

    $this->postJson(lcUrl($company, "transfer-requests/{$id}/submit"))->assertStatus(200);
    $this->postJson(lcUrl($company, "transfer-requests/{$id}/approve"))->assertStatus(403);
    expect(TransferRequest::find($id)->status->value)->toBe('submitted');
});
