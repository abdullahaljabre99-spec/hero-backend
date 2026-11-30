<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Application\Services\TeamScopeService;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Leave\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/SelfServiceTestHelpers.php';

function teamSetup(): array
{
    $company = Company::factory()->create();
    defineLeaveWorkflow($company);
    $mgr = lcEmployee($company);
    $report = lcEmployee($company, ['manager_id' => $mgr->id]);
    $deep = lcEmployee($company, ['manager_id' => $report->id]);
    $peer = lcEmployee($company);                 // not under the manager
    $foreign = lcEmployee(Company::factory()->create());

    return compact('company', 'mgr', 'report', 'deep', 'peer', 'foreign');
}

function teamLeave(Company $company, $employee)
{
    defineLeaveWorkflow($company);
    $type = LeaveType::factory()->create(['company_id' => $company->id]);
    $svc = app(LeaveBalanceService::class);
    $svc->grantEntitlement($svc->findOrCreateAccount($company->id, $employee->id, $type->id, now()->year), 21);

    return app(SubmitLeaveRequestAction::class)->execute(
        $company->id, $employee->id, $type->id, Carbon::parse(now()->year.'-11-10'), Carbon::parse(now()->year.'-11-11'), false, false, null, null, leaveSubmitterId($company),
    );
}

it('lists only direct reports and nobody else', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $r, 'deep' => $d, 'peer' => $p] = teamSetup();
    ssActor($c, ['self_service.team.view'], $mgr);

    $ids = collect($this->getJson(ssUrl('team/employees'))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    expect($ids)->toBe([$r->id])
        ->and($ids)->not->toContain($d->id)->not->toContain($mgr->id)->not->toContain($p->id);
});

it('requires the team permission', function () {
    ['company' => $c, 'mgr' => $mgr] = teamSetup();
    ssActor($c, ssPerms(), $mgr);

    $this->getJson(ssUrl('team/employees'))->assertForbidden();
});

it('shows team attendance only for team members and 404s for out-of-scope employee filters', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $r, 'peer' => $p] = teamSetup();
    foreach ([$r, $p] as $e) {
        AttendanceDailyResult::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'date' => '2026-03-02']);
    }
    ssActor($c, ['self_service.team.view'], $mgr);

    $rows = $this->getJson(ssUrl('team/attendance'))->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['employee_id'])->toBe($r->id);
    $this->getJson(ssUrl('team/attendance?employee_id='.$p->id))->assertNotFound();
    $this->getJson(ssUrl('team/attendance?employee_id='.$mgr->id))->assertNotFound();
});

it('approves and rejects team leave only for direct reports', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $r, 'deep' => $d, 'peer' => $p] = teamSetup();
    $inScope = teamLeave($c, $r);
    $outScope = teamLeave($c, $p);
    $indirect = teamLeave($c, $d);
    ssActor($c, ['self_service.team.view', 'self_service.team.leave_decide'], $mgr);

    $this->postJson(ssUrl("team/leave-requests/{$outScope->id}/approve"))->assertNotFound();
    $this->postJson(ssUrl("team/leave-requests/{$outScope->id}/reject"), ['decision_reason' => 'no'])->assertNotFound();
    expect($outScope->fresh()->status->value)->toBe('pending');
    $this->postJson(ssUrl("team/leave-requests/{$indirect->id}/approve"))->assertNotFound();

    $this->postJson(ssUrl("team/leave-requests/{$inScope->id}/approve"))->assertOk()->assertJsonPath('data.status', 'approved');
});

it('requires a reason to reject team leave and the decide permission', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $r] = teamSetup();
    $leave = teamLeave($c, $r);
    $actor = ssActor($c, ['self_service.team.view'], $mgr);
    $this->postJson(ssUrl("team/leave-requests/{$leave->id}/approve"))->assertForbidden();

    lcGrantPermission($actor, $c, 'self_service.team.leave_decide');
    $this->postJson(ssUrl("team/leave-requests/{$leave->id}/reject"), [])->assertUnprocessable();
    $this->postJson(ssUrl("team/leave-requests/{$leave->id}/reject"), ['decision_reason' => 'Busy period'])->assertOk()->assertJsonPath('data.status', 'rejected');
});

it('never lets a manager decide their own leave through team routes', function () {
    ['company' => $c, 'mgr' => $mgr] = teamSetup();
    $own = teamLeave($c, $mgr);
    ssActor($c, ['self_service.team.view', 'self_service.team.leave_decide'], $mgr);

    $this->postJson(ssUrl("team/leave-requests/{$own->id}/approve"))->assertNotFound();
    expect($own->fresh()->status->value)->toBe('pending');
});

it('does not reach a different companys employees even when ids are guessed', function () {
    ['company' => $c, 'mgr' => $mgr, 'foreign' => $f] = teamSetup();
    $leave = teamLeave($f->company, $f);
    ssActor($c, ['self_service.team.view', 'self_service.team.leave_decide'], $mgr);

    $this->postJson(ssUrl("team/leave-requests/{$leave->id}/approve"))->assertNotFound();
    $this->getJson(ssUrl('team/leave-requests?employee_id='.$f->id))->assertNotFound();
});

it('follows a manager change: the former manager loses the scope immediately', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $r] = teamSetup();
    $newMgr = lcEmployee($c);
    ssActor($c, ['self_service.team.view'], $mgr);
    expect($this->getJson(ssUrl('team/employees'))->json('data'))->toHaveCount(1);

    $r->forceFill(['manager_id' => $newMgr->id])->save();
    expect($this->getJson(ssUrl('team/employees'))->json('data'))->toHaveCount(0);
});

it('excludes former employees from the direct team scope', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $r] = teamSetup();
    $terminated = lcEmployee($c, [
        'manager_id' => $mgr->id,
        'status' => 'terminated',
        'termination_date' => now()->toDateString(),
    ]);
    $inactive = lcEmployee($c, ['manager_id' => $mgr->id, 'status' => 'inactive']);
    ssActor($c, ['self_service.team.view'], $mgr);

    $ids = collect($this->getJson(ssUrl('team/employees'))->assertOk()->json('data'))
        ->pluck('id')->all();
    expect($ids)->toContain($r->id)
        ->not->toContain($terminated->id)
        ->not->toContain($inactive->id);
});

it('terminates on a manager cycle instead of looping', function () {
    $c = Company::factory()->create();
    $a = lcEmployee($c);
    $b = lcEmployee($c, ['manager_id' => $a->id]);
    $a->forceFill(['manager_id' => $b->id])->save();

    expect(app(TeamScopeService::class)->reportingTreeIds($c->id, $a->id))->toBe([$b->id]);
});

it('lets a manager create financial requests only for direct reports', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $report, 'deep' => $deep, 'peer' => $peer, 'foreign' => $foreign] = teamSetup();
    $actor = ssActor($c, ['self_service.team.view', 'self_service.financial_requests.request'], $mgr);
    $advance = FinancialRequestType::factory()->create([
        'company_id' => $c->id,
        'code' => 'advance',
        'name' => 'Advance',
    ]);
    $payload = [
        'employee_id' => $report->id,
        'financial_request_type_id' => $advance->id,
        'amount' => 500,
        'currency' => 'USD',
        'reason' => 'Emergency expense',
        'request_date' => '2026-03-01',
        'installments_count' => 5,
        'installment_amount' => 100,
        'first_installment_date' => '2026-04-01',
    ];

    $created = $this->postJson(ssUrl('team/financial-requests'), $payload)
        ->assertCreated()
        ->assertJsonPath('data.employee_id', $report->id)
        ->assertJsonPath('data.financial_request_type_id', $advance->id)
        ->assertJsonPath('data.status', 'draft');

    expect(FinancialRequest::findOrFail($created->json('data.id'))->requested_by_user_id)->toBe($actor->id);

    foreach ([$mgr, $deep, $peer, $foreign] as $outOfScope) {
        $this->postJson(ssUrl('team/financial-requests'), array_merge($payload, ['employee_id' => $outOfScope->id]))
            ->assertNotFound();
    }
});

it('limits team financial requests to direct reports and requires request permission to create', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $report, 'deep' => $deep, 'peer' => $peer] = teamSetup();
    $type = FinancialRequestType::factory()->create(['company_id' => $c->id]);
    $directRequest = FinancialRequest::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $report->id,
        'financial_request_type_id' => $type->id,
    ]);
    FinancialRequest::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $deep->id,
        'financial_request_type_id' => $type->id,
    ]);
    FinancialRequest::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $peer->id,
        'financial_request_type_id' => $type->id,
    ]);
    ssActor($c, ['self_service.team.view'], $mgr);

    $rows = $this->getJson(ssUrl('team/financial-requests'))->assertOk()->json('data');
    expect($rows)->toHaveCount(1)->and($rows[0]['id'])->toBe($directRequest->id);
    $this->getJson(ssUrl('team/financial-requests?employee_id='.$peer->id))->assertNotFound();
    $this->postJson(ssUrl('team/financial-requests'), [])->assertForbidden();
    $this->getJson(ssUrl('team/financial-requests/'.$directRequest->id))->assertOk();
});

it('allows managers to cancel direct-report requests but not other employees requests', function () {
    ['company' => $c, 'mgr' => $mgr, 'report' => $report, 'peer' => $peer] = teamSetup();
    $type = FinancialRequestType::factory()->create(['company_id' => $c->id]);
    $directRequest = FinancialRequest::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $report->id,
        'financial_request_type_id' => $type->id,
        'status' => 'draft',
    ]);
    $peerRequest = FinancialRequest::factory()->create([
        'company_id' => $c->id,
        'employee_id' => $peer->id,
        'financial_request_type_id' => $type->id,
        'status' => 'draft',
    ]);
    ssActor($c, ['self_service.team.view', 'self_service.financial_requests.request'], $mgr);

    $this->postJson(ssUrl("team/financial-requests/{$directRequest->id}/cancel"))
        ->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson(ssUrl("team/financial-requests/{$peerRequest->id}/cancel"))->assertNotFound();
});
