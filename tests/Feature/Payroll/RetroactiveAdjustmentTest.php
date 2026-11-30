<?php

use App\Application\Actions\Payroll\ApplyRetroactiveAdjustmentAction;
use App\Application\Actions\Payroll\AssignRetroactiveAdjustmentAction;
use App\Application\Actions\Payroll\CalculatePayrollPeriodAction;
use App\Application\Actions\Payroll\CreateRetroactiveAdjustmentAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Enums\RetroactiveAdjustmentStatus;
use App\Domain\Payroll\Exceptions\RetroactiveAdjustmentException;
use App\Domain\Payroll\Models\ExchangeRate;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function retroUser(Company $company, array $permissions = ['payroll.retroactive_adjustments.manage']): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    foreach ($permissions as $permission) {
        grantPermission($user, $permission, $company->id);
    }

    return $user;
}

/** Closed January period with an approved record, plus its snapshot for immutability checks. */
function closedJanuary(Company $company, Employee $employee): array
{
    $period = PayrollPeriod::factory()->closed()->create([
        'company_id' => $company->id,
        'period_label' => 'January 2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-01-31',
    ]);
    $record = PayrollEmployeeRecord::factory()->create([
        'company_id' => $company->id,
        'payroll_period_id' => $period->id,
        'employee_id' => $employee->id,
        'base_salary_amount' => 3000,
        'gross_amount' => 3000,
        'net_amount' => 3000,
        'status' => 'approved',
    ]);

    return [$period, $record];
}

function openFebruary(Company $company): PayrollPeriod
{
    return PayrollPeriod::factory()->create([
        'company_id' => $company->id,
        'period_label' => 'February 2026',
        'start_date' => '2026-02-01',
        'end_date' => '2026-02-28',
        'status' => 'open',
    ]);
}

test('creating an adjustment against a closed period assigns and applies it to the next open payroll', function () {
    $company = Company::factory()->create();
    $user = retroUser($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    $february = openFebruary($company);

    $response = $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", [
        'employee_id' => $employee->id,
        'original_period_id' => $january->id,
        'amount' => 100,
        'direction' => 'addition',
        'explanation' => 'Missed allowance in January.',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.original_period_id', $january->id)
        ->assertJsonPath('data.target_open_period_id', $february->id)
        ->assertJsonPath('data.source_type', 'manual')
        ->assertJsonPath('data.created_by_user_id', $user->id);
});

test('the applied adjustment is a traceable payroll line and affects totals exactly for additions and deductions', function () {
    $company = Company::factory()->create();
    retroUser($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    $february = openFebruary($company);

    $create = app(CreateRetroactiveAdjustmentAction::class);
    $add = $create->execute($employee, $january, '100.00', 'addition', 'USD', 'late bonus', 'manual', null, 1);
    $ded = $create->execute($employee, $january, '33.33', 'deduction', 'USD', 'overpaid', 'manual', null, 1);

    $record = PayrollEmployeeRecord::where('payroll_period_id', $february->id)->where('employee_id', $employee->id)->firstOrFail();
    $line = PayrollLine::where('source_type', 'retroactive_adjustment')->where('source_id', $add->id)->firstOrFail();

    expect($line->direction)->toBe('addition')
        ->and($line->calculation_metadata['original_period_id'])->toBe($january->id)
        ->and($line->calculation_metadata['explanation'])->toBe('late bonus')
        ->and((string) $record->other_additions_total)->toBe('100.00')
        ->and((string) $record->deductions_total)->toBe('33.33')
        ->and((string) $record->net_amount)->toBe('66.67');
    expect($ded->status)->toBe(RetroactiveAdjustmentStatus::Applied);
});

test('the original closed payroll and period are never modified', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january, $januaryRecord] = closedJanuary($company, $employee);
    openFebruary($company);

    $recordBefore = $januaryRecord->fresh()->toArray();
    $periodBefore = $january->fresh()->toArray();

    app(CreateRetroactiveAdjustmentAction::class)->execute($employee, $january, '100.00', 'deduction', 'USD', 'x', 'manual', null, 1);

    expect($januaryRecord->fresh()->toArray())->toEqual($recordBefore)
        ->and($january->fresh()->toArray())->toEqual($periodBefore)
        ->and(PayrollLine::where('payroll_employee_record_id', $januaryRecord->id)->count())->toBe(0);
});

test('with no open period the adjustment stays pending, and can be assigned once a period opens', function () {
    $company = Company::factory()->create();
    retroUser($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);

    $adjustment = app(CreateRetroactiveAdjustmentAction::class)->execute($employee, $january, '10', 'addition', 'USD', 'x', 'manual', null, 1);
    expect($adjustment->status)->toBe(RetroactiveAdjustmentStatus::Pending)->and($adjustment->target_open_period_id)->toBeNull();

    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments/{$adjustment->id}/assign")
        ->assertStatus(409)->assertJsonPath('error', 'retroactive_no_eligible_open_period');

    $february = openFebruary($company);

    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments/{$adjustment->id}/assign")
        ->assertOk()->assertJsonPath('data.status', 'applied')->assertJsonPath('data.target_open_period_id', $february->id);
});

test('an adjustment cannot be applied twice', function () {
    $company = Company::factory()->create();
    retroUser($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    openFebruary($company);

    $adjustment = app(CreateRetroactiveAdjustmentAction::class)->execute($employee, $january, '10', 'addition', 'USD', 'x', 'manual', null, 1);

    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments/{$adjustment->id}/apply")
        ->assertStatus(409)->assertJsonPath('error', 'retroactive_already_applied');

    expect(PayrollLine::where('source_type', 'retroactive_adjustment')->count())->toBe(1);
});

test('a target period that is no longer open (approved or closed) never receives the adjustment', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    $february = openFebruary($company);
    $february->update(['status' => 'approved']);

    $adjustment = RetroactiveAdjustment::factory()->assigned($february)->create([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'original_period_id' => $january->id,
    ]);

    expect(fn () => app(ApplyRetroactiveAdjustmentAction::class)->execute($adjustment))
        ->toThrow(RetroactiveAdjustmentException::class);

    $february->update(['status' => 'closed']);
    expect(fn () => app(ApplyRetroactiveAdjustmentAction::class)->execute($adjustment->fresh()))
        ->toThrow(RetroactiveAdjustmentException::class);

    expect(PayrollLine::where('source_type', 'retroactive_adjustment')->count())->toBe(0);
});

test('the next-open resolver skips locked periods and periods before the original', function () {
    $company = Company::factory()->create();
    retroUser($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    PayrollPeriod::factory()->approved()->create(['company_id' => $company->id, 'start_date' => '2026-02-01', 'end_date' => '2026-02-28']);
    $march = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'status' => 'open']);

    $adjustment = app(CreateRetroactiveAdjustmentAction::class)->execute($employee, $january, '5', 'addition', 'USD', 'x', 'manual', null, 1);

    expect($adjustment->target_open_period_id)->toBe($march->id);
});

test('only a closed period can be corrected retroactively, and direction/amount are validated', function () {
    $company = Company::factory()->create();
    retroUser($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    $february = openFebruary($company);

    $base = ['employee_id' => $employee->id, 'original_period_id' => $january->id, 'amount' => 10, 'direction' => 'addition', 'explanation' => 'x'];

    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", array_merge($base, ['original_period_id' => $february->id]))
        ->assertStatus(409)->assertJsonPath('error', 'retroactive_original_period_not_closed');
    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", array_merge($base, ['amount' => 0]))->assertStatus(422);
    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", array_merge($base, ['direction' => 'sideways']))->assertStatus(422);
    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", array_merge($base, ['source_type' => 'attendance_correction', 'source_id' => 99999]))
        ->assertStatus(422)->assertJsonPath('error', 'retroactive_invalid_source_reference');
});

test('source_type is an open vocabulary and a source operation cannot be duplicated', function () {
    $company = Company::factory()->create();
    retroUser($company);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    openFebruary($company);

    $payload = ['employee_id' => $employee->id, 'original_period_id' => $january->id, 'amount' => 10, 'direction' => 'addition', 'explanation' => 'x', 'source_type' => 'future_domain_event', 'source_id' => 42];

    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", $payload)->assertStatus(201)->assertJsonPath('data.source_type', 'future_domain_event');
    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", $payload)->assertStatus(409)->assertJsonPath('error', 'retroactive_duplicate_source');
});

test('a foreign-currency adjustment is converted with the existing exchange-rate mechanism; a missing rate leaves it assigned', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    openFebruary($company);

    $adjustment = app(CreateRetroactiveAdjustmentAction::class)->execute($employee, $january, '10.00', 'addition', 'EUR', 'x', 'manual', null, 1);
    expect($adjustment->status)->toBe(RetroactiveAdjustmentStatus::Assigned);

    ExchangeRate::factory()->create(['company_id' => $company->id, 'source_currency' => 'EUR', 'target_currency' => 'USD', 'rate' => '1.100000', 'effective_date' => '2026-01-01']);
    $applied = app(ApplyRetroactiveAdjustmentAction::class)->execute($adjustment);

    $line = PayrollLine::where('source_id', $applied->id)->where('source_type', 'retroactive_adjustment')->firstOrFail();
    expect($applied->status)->toBe(RetroactiveAdjustmentStatus::Applied)
        ->and($line->currency)->toBe('EUR')
        ->and((string) $line->amount_in_period_currency)->toBe('11.00');
});

test('recalculating the target payroll keeps applied retroactive lines', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id, 'current_salary' => 3000, 'salary_currency' => 'USD', 'status' => 'active']);
    [$january] = closedJanuary($company, $employee);
    $february = openFebruary($company);

    app(CreateRetroactiveAdjustmentAction::class)->execute($employee, $january, '100.00', 'addition', 'USD', 'x', 'manual', null, 1);
    app(CalculatePayrollPeriodAction::class)->execute($february);

    $record = PayrollEmployeeRecord::where('payroll_period_id', $february->id)->where('employee_id', $employee->id)->firstOrFail();

    expect(PayrollLine::where('payroll_employee_record_id', $record->id)->where('source_type', 'retroactive_adjustment')->count())->toBe(1)
        ->and((string) $record->gross_amount)->toBe('3100.00');
});

test('authorization: viewing and managing require the granular payroll permissions', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    openFebruary($company);

    retroUser($company, []); // authenticated, no permissions
    $payload = ['employee_id' => $employee->id, 'original_period_id' => $january->id, 'amount' => 10, 'direction' => 'addition', 'explanation' => 'x'];
    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", $payload)->assertForbidden();
    $this->getJson("/api/companies/{$company->id}/retroactive-adjustments")->assertForbidden();

    retroUser($company, ['payroll.view']);
    $this->getJson("/api/companies/{$company->id}/retroactive-adjustments")->assertOk();
    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments", $payload)->assertForbidden();
});

test('tenant isolation: another company cannot see, create against, assign or apply this company records', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    $adjustment = RetroactiveAdjustment::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'original_period_id' => $january->id]);

    retroUser($other, ['payroll.retroactive_adjustments.manage', 'payroll.view']);

    $this->getJson("/api/companies/{$company->id}/retroactive-adjustments/{$adjustment->id}")->assertForbidden();
    $this->postJson("/api/companies/{$company->id}/retroactive-adjustments/{$adjustment->id}/assign")->assertForbidden();
    $this->postJson("/api/companies/{$other->id}/retroactive-adjustments", [
        'employee_id' => $employee->id, 'original_period_id' => $january->id, 'amount' => 10, 'direction' => 'addition', 'explanation' => 'x',
    ])->assertNotFound();
    $this->getJson("/api/companies/{$other->id}/retroactive-adjustments/{$adjustment->id}")->assertNotFound();
});

test('the database rejects a retroactive adjustment whose company does not match its employee or period', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);

    expect(fn () => RetroactiveAdjustment::factory()->create([
        'company_id' => $other->id,
        'employee_id' => $employee->id,
        'original_period_id' => $january->id,
    ]))->toThrow(QueryException::class);
});

test('the manual-adjustment path still refuses a closed period (regression)', function () {
    $company = Company::factory()->create();
    retroUser($company, ['payroll.manual_adjustments.manage']);
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [, $record] = closedJanuary($company, $employee);

    $this->postJson("/api/companies/{$company->id}/payroll-employee-records/{$record->id}/manual-adjustments", [
        'new_value' => 50, 'direction' => 'addition', 'reason' => 'x',
    ])->assertStatus(409)->assertJsonPath('error', 'payroll_period_closed');
});

test('assign then apply as explicit steps follows pending, assigned, applied', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    [$january] = closedJanuary($company, $employee);
    $february = openFebruary($company);
    $adjustment = RetroactiveAdjustment::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'original_period_id' => $january->id]);

    $assigned = app(AssignRetroactiveAdjustmentAction::class)->execute($adjustment);
    expect($assigned->status)->toBe(RetroactiveAdjustmentStatus::Assigned)->and($assigned->target_open_period_id)->toBe($february->id);

    $applied = app(ApplyRetroactiveAdjustmentAction::class)->execute($assigned);
    expect($applied->status)->toBe(RetroactiveAdjustmentStatus::Applied)->and($applied->applied_at)->not->toBeNull();
});
