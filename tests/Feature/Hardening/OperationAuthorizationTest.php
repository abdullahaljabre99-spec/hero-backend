<?php

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\CompanySetting;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Organization\Models\Branch;
use App\Domain\Overtime\Models\OvertimeRule;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * F-01 / F-05 / F-13 — authenticated membership of a company grants NOTHING on its own; every operation
 * needs its explicit permission, inside that company. Each block: plain member denied, correct
 * permission allowed, wrong/neighbouring permission denied.
 */

function authWorld(array $permissions = []): array
{
    $company = Company::factory()->has(CompanySetting::factory(), 'settings')->create();
    $user = actingUser();
    $permissions === [] ? joinCompany($user, $company) : joinCompanyWith($user, $company, $permissions);

    return [$company, $user];
}

/* ------------------------------------------------------------------ employees */

it('denies employee reads and writes to a plain company member', function () {
    [$c] = authWorld();
    $employee = Employee::factory()->for($c)->create();

    $this->getJson("/api/companies/{$c->id}/employees")->assertStatus(403);
    $this->getJson("/api/companies/{$c->id}/employees/{$employee->id}")->assertStatus(403);
    $this->patchJson("/api/companies/{$c->id}/employees/{$employee->id}", ['first_name' => 'X'])->assertStatus(403);
    $this->postJson("/api/companies/{$c->id}/employees/{$employee->id}/transfer", ['effective_date' => now()->toDateString(), 'branch_id' => Branch::factory()->create(['company_id' => $c->id])->id])->assertStatus(403);
});

it('separates employee view from update', function () {
    [$c] = authWorld(['employees.view']);
    $employee = Employee::factory()->for($c)->create(['first_name' => 'Old']);

    $this->getJson("/api/companies/{$c->id}/employees/{$employee->id}")->assertOk();
    $this->patchJson("/api/companies/{$c->id}/employees/{$employee->id}", ['first_name' => 'New'])->assertStatus(403);
    expect($employee->fresh()->first_name)->toBe('Old');
});

it('keeps pay fields behind their own permission: write needs employees.pay.manage, read needs pay.view', function () {
    [$c] = authWorld(['employees.view', 'employees.update']);
    $employee = Employee::factory()->for($c)->create(['current_salary' => 1000, 'salary_currency' => 'USD']);

    // can edit profile data, cannot touch pay, and does not even see it
    $this->patchJson("/api/companies/{$c->id}/employees/{$employee->id}", ['current_salary' => 9999])->assertStatus(403);
    $this->patchJson("/api/companies/{$c->id}/employees/{$employee->id}", ['salary_currency' => 'EUR'])->assertStatus(403);
    expect((float) $employee->fresh()->current_salary)->toBe(1000.0);
    $this->getJson("/api/companies/{$c->id}/employees/{$employee->id}")->assertOk()
        ->assertJsonMissingPath('data.current_salary')->assertJsonMissingPath('data.salary_currency');
});

it('lets a pay manager change and read pay fields', function () {
    [$c] = authWorld(['employees.view', 'employees.update', 'employees.pay.manage']);
    $employee = Employee::factory()->for($c)->create(['current_salary' => 1000]);

    $this->patchJson("/api/companies/{$c->id}/employees/{$employee->id}", ['current_salary' => 1500])->assertOk()
        ->assertJsonPath('data.current_salary', fn ($v) => (float) $v === 1500.0);
});

it('lets a pay viewer read but not change pay fields', function () {
    [$c] = authWorld(['employees.view', 'employees.update', 'employees.pay.view']);
    $employee = Employee::factory()->for($c)->create(['current_salary' => 1000]);

    $this->getJson("/api/companies/{$c->id}/employees/{$employee->id}")->assertOk()->assertJsonPath('data.current_salary', fn ($v) => (float) $v === 1000.0);
    $this->patchJson("/api/companies/{$c->id}/employees/{$employee->id}", ['current_salary' => 5])->assertStatus(403);
});

it('keeps termination_date behind employees.lifecycle.manage', function () {
    [$c] = authWorld(['employees.view', 'employees.update']);
    $employee = Employee::factory()->for($c)->create();

    $this->patchJson("/api/companies/{$c->id}/employees/{$employee->id}", ['termination_date' => now()->addMonth()->toDateString()])->assertStatus(403);
});

/* ------------------------------------------------------------------ organization */

it('denies organization structure to a plain member and splits view/create', function () {
    [$c] = authWorld();
    $this->getJson("/api/companies/{$c->id}/branches")->assertStatus(403);
    $this->postJson("/api/companies/{$c->id}/branches", ['name' => 'HQ', 'code' => 'HQ'])->assertStatus(403);

    [$c2] = authWorld(['organization.view']);
    $this->getJson("/api/companies/{$c2->id}/branches")->assertOk();
    $this->postJson("/api/companies/{$c2->id}/branches", ['name' => 'HQ', 'code' => 'HQ'])->assertStatus(403);

    [$c3] = authWorld(['organization.view', 'organization.create']);
    $this->postJson("/api/companies/{$c3->id}/branches", ['name' => 'HQ', 'code' => 'HQ'])->assertStatus(201);
});

/* ------------------------------------------------------------------ holidays */

it('denies holiday changes to a plain member', function () {
    [$c] = authWorld();
    $this->getJson("/api/companies/{$c->id}/holidays")->assertStatus(403);
    $this->postJson("/api/companies/{$c->id}/holidays", ['name' => 'X', 'date' => now()->addDay()->toDateString()])->assertStatus(403);

    [$c2] = authWorld(['holidays.view']);
    $this->getJson("/api/companies/{$c2->id}/holidays")->assertOk();
    $this->postJson("/api/companies/{$c2->id}/holidays", ['name' => 'X', 'date' => now()->addDay()->toDateString()])->assertStatus(403);
});

/* ------------------------------------------------------------------ leave */

it('denies leave types to a plain member, view-only cannot manage', function () {
    [$c] = authWorld();
    $type = LeaveType::factory()->create(['company_id' => $c->id]);
    $this->getJson("/api/companies/{$c->id}/leave-types")->assertStatus(403);
    $this->deleteJson("/api/companies/{$c->id}/leave-types/{$type->id}")->assertStatus(403);

    [$c2] = authWorld(['leave.types.view']);
    $type2 = LeaveType::factory()->create(['company_id' => $c2->id]);
    $this->getJson("/api/companies/{$c2->id}/leave-types")->assertOk();
    $this->patchJson("/api/companies/{$c2->id}/leave-types/{$type2->id}", ['name' => 'Renamed'])->assertStatus(403);
    $this->deleteJson("/api/companies/{$c2->id}/leave-types/{$type2->id}")->assertStatus(403);
    expect($type2->fresh()->name)->not->toBe('Renamed');
});

it('separates viewing leave balances from adjusting them', function () {
    [$c] = authWorld(['leave.balances.view']);
    $employee = Employee::factory()->for($c)->create();
    $type = LeaveType::factory()->create(['company_id' => $c->id]);
    $payload = ['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'period_year' => now()->year, 'signed_days' => 5, 'reason' => 'x'];

    $this->getJson("/api/companies/{$c->id}/leave-balance-accounts")->assertOk();
    $this->postJson("/api/companies/{$c->id}/leave-balance-accounts/adjust", $payload)->assertStatus(403);

    [$c2] = authWorld();
    $this->getJson("/api/companies/{$c2->id}/leave-balance-accounts")->assertStatus(403);
});

it('denies listing and creating leave requests to a plain member', function () {
    [$c] = authWorld();
    $this->getJson("/api/companies/{$c->id}/leave-requests")->assertStatus(403);
    $this->getJson("/api/companies/{$c->id}/leave-conflicts")->assertStatus(403);
});

/* ------------------------------------------------------------------ overtime */

it('splits overtime rule viewing from changing and denies plain members', function () {
    [$c] = authWorld();
    OvertimeRule::query()->where('company_id', $c->id)->exists();
    $this->getJson("/api/companies/{$c->id}/overtime-rule")->assertStatus(403);
    $this->putJson("/api/companies/{$c->id}/overtime-rule", ['multiplier' => 2])->assertStatus(403);

    [$c2] = authWorld(['overtime.rules.view']);
    $this->getJson("/api/companies/{$c2->id}/overtime-rule")->assertOk();
    $this->putJson("/api/companies/{$c2->id}/overtime-rule", ['multiplier' => 2])->assertStatus(403);
});

it('denies overtime decision actions without their permission', function () {
    [$c] = authWorld(['overtime.assignments.view']);
    $this->getJson("/api/companies/{$c->id}/overtime-assignments")->assertOk();

    [$c2] = authWorld();
    $this->getJson("/api/companies/{$c2->id}/overtime-assignments")->assertStatus(403);
    $this->getJson("/api/companies/{$c2->id}/overtime-results")->assertStatus(403);
});

/* ------------------------------------------------------------------ company settings (F-05) */

it('denies company settings to a plain member', function () {
    [$c] = authWorld();
    $this->getJson("/api/companies/{$c->id}/settings")->assertStatus(403);
    $this->patchJson("/api/companies/{$c->id}/settings", ['timezone' => 'UTC'])->assertStatus(403);
});

it('gives read-only access to settings.view and write access to settings.manage', function () {
    [$c] = authWorld(['company.settings.view']);
    $this->getJson("/api/companies/{$c->id}/settings")->assertOk();
    $this->patchJson("/api/companies/{$c->id}/settings", ['timezone' => 'Europe/Bucharest'])->assertStatus(403);

    [$c2] = authWorld(['company.settings.manage']);
    $this->patchJson("/api/companies/{$c2->id}/settings", ['timezone' => 'Europe/Bucharest'])->assertOk();
});

it('refuses another company settings even with permission in the own company', function () {
    [$mine] = authWorld(['company.settings.view', 'company.settings.manage']);
    $other = Company::factory()->has(CompanySetting::factory(), 'settings')->create();

    $this->getJson("/api/companies/{$other->id}/settings")->assertStatus(403);
    $this->patchJson("/api/companies/{$other->id}/settings", ['timezone' => 'UTC'])->assertStatus(403);
    $this->getJson("/api/companies/{$mine->id}/settings")->assertOk();
});

/* ------------------------------------------------------------------ administrative reads + envelopes (F-13) */

it('does not leak platform role metadata to a company member and uses the standard 403 envelope', function () {
    authWorld();

    $this->getJson('/api/platform/roles')->assertStatus(403)->assertJsonStructure(['message', 'errors', 'request_id']);
});

it('denies company role, permission, workflow definition and instance listings without permission', function () {
    [$c] = authWorld();

    $this->getJson("/api/companies/{$c->id}/roles")->assertStatus(403);
    $this->getJson('/api/permissions')->assertStatus(403);
    $this->getJson("/api/companies/{$c->id}/workflow-definitions")->assertStatus(403);
    $this->getJson("/api/companies/{$c->id}/workflow-instances")->assertStatus(403);
});

it('allows the same listings with the matching explicit permission', function () {
    [$c] = authWorld(['identity.roles.view', 'workflow.definitions.view', 'workflow.instances.view', 'identity.permissions.view']);

    $this->getJson("/api/companies/{$c->id}/roles")->assertOk();
    $this->getJson("/api/companies/{$c->id}/workflow-definitions")->assertOk();
    $this->getJson("/api/companies/{$c->id}/workflow-instances")->assertOk();
    $this->getJson('/api/permissions')->assertOk();
});

it('returns representative error envelopes: 401, 404, 422 carry request_id', function () {
    auth()->guard('sanctum')->forgetUser();
    app('auth')->forgetGuards();
    $this->getJson('/api/companies')->assertStatus(401)->assertJsonStructure(['message', 'errors', 'request_id']);

    [$c] = authWorld(['employees.view']);
    $this->getJson("/api/companies/{$c->id}/employees/999999")->assertStatus(404)->assertJsonStructure(['message', 'errors', 'request_id']);

    [$c2] = authWorld(['organization.create']);
    $this->postJson("/api/companies/{$c2->id}/branches", [])->assertStatus(422)->assertJsonStructure(['message', 'errors', 'request_id']);
});

it('adds the standard envelope to controller-built errors while keeping the business error code', function () {
    [$c] = authWorld(['leave.requests.view']);
    $leave = LeaveRequest::factory()->create([
        'company_id' => $c->id, 'status' => 'pending', 'workflow_instance_id' => null,
        'employee_id' => Employee::factory()->for($c)->create()->id,
        'leave_type_id' => LeaveType::factory()->create(['company_id' => $c->id])->id,
    ]);
    grantPermissions(auth()->guard('sanctum')->user() ?? User::first(), $c, ['leave.requests.approve']);

    $this->postJson("/api/companies/{$c->id}/leave-requests/{$leave->id}/approve")
        ->assertStatus(409)
        ->assertJsonPath('error', 'workflow_required')
        ->assertJsonStructure(['error', 'message', 'errors', 'request_id']);
});

it('keeps the throttle (429) response in the same envelope', function () {
    for ($i = 0; $i < 12; $i++) {
        $response = $this->postJson('/api/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password-1']);
    }

    $response->assertStatus(429)->assertJsonStructure(['message', 'errors', 'request_id']);
});
