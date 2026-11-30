<?php

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\LifecycleSetting;
use App\Domain\Lifecycle\Models\ProbationRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/LifecycleTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-03-15'));

function probationPerms(): array
{
    return ['probation.view', 'probation.manage', 'probation.decide', 'lifecycle_settings.manage'];
}

test('a probation period is recorded with start/end dates and mirrored on the employee snapshot', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);

    $this->postJson(lcUrl($company, "employees/{$employee->id}/probation"), ['start_date' => '2026-03-01', 'planned_end_date' => '2026-06-01'])
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.start_date', '2026-03-01')
        ->assertJsonPath('data.planned_end_date', '2026-06-01');

    $fresh = $employee->fresh();
    expect($fresh->probation_start_date->toDateString())->toBe('2026-03-01')->and($fresh->probation_end_date->toDateString())->toBe('2026-06-01');
});

test('the probation end date must be after the start date', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);

    $this->postJson(lcUrl($company, "employees/{$employee->id}/probation"), ['start_date' => '2026-03-01', 'planned_end_date' => '2026-03-01'])->assertStatus(422);
});

test('without an explicit end date the company default duration is used, and with neither it is refused', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    $url = lcUrl($company, "employees/{$employee->id}/probation");

    // No hard-coded duration exists anywhere: with no policy and no end date the request fails.
    $this->postJson($url, ['start_date' => '2026-03-01'])->assertStatus(422)->assertJsonPath('error', 'probation_end_required');

    $this->putJson(lcUrl($company, 'lifecycle-settings'), ['probation_default_duration_days' => 45])->assertStatus(200);

    $this->postJson($url, ['start_date' => '2026-03-01'])->assertStatus(201)->assertJsonPath('data.planned_end_date', '2026-04-15');
});

test('an employee cannot have two active probation periods and an inactive employee cannot start one', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    $inactive = lcEmployee($company, ['status' => 'inactive']);

    $this->postJson(lcUrl($company, "employees/{$employee->id}/probation"), ['start_date' => '2026-03-01', 'planned_end_date' => '2026-06-01'])->assertStatus(201);
    $this->postJson(lcUrl($company, "employees/{$employee->id}/probation"), ['start_date' => '2026-03-02', 'planned_end_date' => '2026-07-01'])
        ->assertStatus(409)->assertJsonPath('error', 'probation_already_active');
    $this->postJson(lcUrl($company, "employees/{$inactive->id}/probation"), ['start_date' => '2026-03-01', 'planned_end_date' => '2026-06-01'])
        ->assertStatus(409)->assertJsonPath('error', 'lifecycle_employee_not_active');
});

test('confirming an employee records the decision and ends probation immediately when confirmed early', function () {
    $company = Company::factory()->create();
    $actor = lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    $record = ProbationRecord::create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-01-01',
        'planned_end_date' => '2026-06-30', 'status' => 'active',
    ]);
    $employee->update(['probation_start_date' => '2026-01-01', 'probation_end_date' => '2026-06-30']);

    $this->postJson(lcUrl($company, "probations/{$record->id}/confirm"), ['notes' => 'strong performance'])
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.actual_end_date', '2026-03-15')
        ->assertJsonPath('data.decided_by_user_id', $actor->id)
        ->assertJsonPath('data.decision_notes', 'strong performance');

    // Leave reads employees.probation_end_date: it no longer lies in the future.
    expect($employee->fresh()->probation_end_date->toDateString())->toBe('2026-03-15');

    // A decided probation cannot be decided again, and a new one may now start.
    $this->postJson(lcUrl($company, "probations/{$record->id}/confirm"))->assertStatus(409)->assertJsonPath('error', 'probation_not_active');
    $this->postJson(lcUrl($company, "probations/{$record->id}/terminate"), ['effective_date' => '2026-03-15'])->assertStatus(409);
});

test('confirming after the planned end keeps the original end date on the employee', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    $record = ProbationRecord::create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2025-10-01',
        'planned_end_date' => '2026-01-01', 'status' => 'active',
    ]);
    $employee->update(['probation_start_date' => '2025-10-01', 'probation_end_date' => '2026-01-01']);

    $this->postJson(lcUrl($company, "probations/{$record->id}/confirm"))->assertStatus(200);

    expect($employee->fresh()->probation_end_date->toDateString())->toBe('2026-01-01');
});

test('termination during probation is a permitted path that records the decision and sets the termination snapshot', function () {
    $company = Company::factory()->create();
    $actor = lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    $record = ProbationRecord::create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-02-01',
        'planned_end_date' => '2026-08-01', 'status' => 'active',
    ]);

    $this->postJson(lcUrl($company, "probations/{$record->id}/terminate"), ['effective_date' => '2026-03-20', 'notes' => 'not a fit'])
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'terminated')
        ->assertJsonPath('data.termination_effective_date', '2026-03-20')
        ->assertJsonPath('data.decided_by_user_id', $actor->id);

    $fresh = $employee->fresh();
    expect($fresh->status)->toBe('terminated')->and($fresh->termination_date->toDateString())->toBe('2026-03-20');
});

test('termination cannot precede the probation start', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    $record = ProbationRecord::create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-02-01',
        'planned_end_date' => '2026-08-01', 'status' => 'active',
    ]);

    $this->postJson(lcUrl($company, "probations/{$record->id}/terminate"), ['effective_date' => '2026-01-15'])->assertStatus(422);
    expect($employee->fresh()->status)->toBe('active');
});

test('company policy can disable termination during probation', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    $record = ProbationRecord::create([
        'company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-02-01',
        'planned_end_date' => '2026-08-01', 'status' => 'active',
    ]);

    $this->putJson(lcUrl($company, 'lifecycle-settings'), ['allow_probation_termination' => false])->assertStatus(200);

    $this->postJson(lcUrl($company, "probations/{$record->id}/terminate"), ['effective_date' => '2026-03-20'])
        ->assertStatus(409)->assertJsonPath('error', 'probation_termination_not_allowed');

    expect($record->fresh()->status->value)->toBe('active')->and($employee->fresh()->status)->toBe('active');
});

test('the policy flag is per company', function () {
    $a = Company::factory()->create();
    $b = Company::factory()->create();
    LifecycleSetting::create(['company_id' => $a->id, 'allow_probation_termination' => false]);
    lcUser($b, probationPerms());

    $this->getJson(lcUrl($b, 'lifecycle-settings'))->assertStatus(200)->assertJsonPath('data.allow_probation_termination', true);
});

test('probations ending soon follow the configured reminder window (reminder foundation)', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $soon = lcEmployee($company);
    $later = lcEmployee($company);
    $a = ProbationRecord::create(['company_id' => $company->id, 'employee_id' => $soon->id, 'start_date' => '2026-01-01', 'planned_end_date' => '2026-03-25', 'status' => 'active']);
    ProbationRecord::create(['company_id' => $company->id, 'employee_id' => $later->id, 'start_date' => '2026-01-01', 'planned_end_date' => '2026-09-25', 'status' => 'active']);

    $this->getJson(lcUrl($company, 'probations?ending_soon=1'))->assertJsonCount(0, 'data');

    $this->putJson(lcUrl($company, 'lifecycle-settings'), ['probation_warning_days' => 14])->assertStatus(200);
    $this->getJson(lcUrl($company, 'probations?ending_soon=1'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a->id);
});

test('probation history is kept per employee and filterable', function () {
    $company = Company::factory()->create();
    lcUser($company, probationPerms());
    $employee = lcEmployee($company);
    ProbationRecord::create(['company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2024-01-01', 'planned_end_date' => '2024-04-01', 'status' => 'terminated']);
    $this->postJson(lcUrl($company, "employees/{$employee->id}/probation"), ['start_date' => '2026-03-01', 'planned_end_date' => '2026-06-01'])->assertStatus(201);

    $this->getJson(lcUrl($company, "probations?employee_id={$employee->id}"))->assertJsonCount(2, 'data');
    $this->getJson(lcUrl($company, "probations?employee_id={$employee->id}&status=active"))->assertJsonCount(1, 'data');
});

test('probation is tenant-isolated', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    lcUser($company, probationPerms());
    $foreign = lcEmployee($other);
    $record = ProbationRecord::create(['company_id' => $other->id, 'employee_id' => $foreign->id, 'start_date' => '2026-02-01', 'planned_end_date' => '2026-08-01', 'status' => 'active']);

    $this->postJson(lcUrl($company, "employees/{$foreign->id}/probation"), ['start_date' => '2026-03-01', 'planned_end_date' => '2026-06-01'])->assertStatus(404);
    $this->getJson(lcUrl($company, "probations/{$record->id}"))->assertStatus(404);
    $this->postJson(lcUrl($company, "probations/{$record->id}/confirm"))->assertStatus(404);
    $this->postJson(lcUrl($company, "probations/{$record->id}/terminate"), ['effective_date' => '2026-03-20'])->assertStatus(404);
    expect($record->fresh()->status->value)->toBe('active');
});

test('probation actions are authorized: start needs manage, deciding needs decide, and the employee cannot decide their own', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = lcEmployee($company);
    $record = ProbationRecord::create(['company_id' => $company->id, 'employee_id' => $employee->id, 'start_date' => '2026-02-01', 'planned_end_date' => '2026-08-01', 'status' => 'active']);

    $this->getJson(lcUrl($company, 'probations'))->assertStatus(401);

    lcUser($company, ['probation.view']);
    $this->getJson(lcUrl($company, 'probations'))->assertStatus(200);
    $this->postJson(lcUrl($company, "employees/{$employee->id}/probation"), ['start_date' => '2026-03-01', 'planned_end_date' => '2026-06-01'])->assertStatus(403);
    $this->postJson(lcUrl($company, "probations/{$record->id}/confirm"))->assertStatus(403);

    lcUser($company, ['probation.decide', 'probation.view'], $employee);
    $this->postJson(lcUrl($company, "probations/{$record->id}/confirm"))->assertStatus(403);
    $this->postJson(lcUrl($company, "probations/{$record->id}/terminate"), ['effective_date' => '2026-03-20'])->assertStatus(403);

    lcUser($other, ['probation.view', 'probation.manage', 'probation.decide']);
    $this->getJson(lcUrl($company, 'probations'))->assertStatus(403);
    $this->postJson(lcUrl($company, "probations/{$record->id}/confirm"))->assertStatus(403);

    expect($record->fresh()->status->value)->toBe('active');
});
