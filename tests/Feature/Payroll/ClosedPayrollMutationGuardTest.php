<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Exceptions\PayrollLockedException;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollManualAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function closedPayrollFixture(): array
{
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    grantPermissions($user, $company, [
        'payroll.periods.manage',
        'payroll.manual_adjustments.manage',
    ]);

    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'current_salary' => 2500,
        'salary_currency' => 'USD',
    ]);
    $period = PayrollPeriod::factory()->closed()->create([
        'company_id' => $company->id,
        'period_label' => 'Closed test period',
        'start_date' => '2026-01-01',
        'end_date' => '2026-01-31',
        'currency' => 'USD',
    ]);
    $record = PayrollEmployeeRecord::factory()->calculated()->create([
        'company_id' => $company->id,
        'payroll_period_id' => $period->id,
        'employee_id' => $employee->id,
        'base_salary_amount' => 2500,
        'gross_amount' => 2500,
        'net_amount' => 2500,
    ]);
    $line = PayrollLine::factory()->create([
        'company_id' => $company->id,
        'payroll_employee_record_id' => $record->id,
        'amount' => 2500,
        'amount_in_period_currency' => 2500,
    ]);
    $adjustment = PayrollManualAdjustment::factory()->create([
        'company_id' => $company->id,
        'payroll_period_id' => $period->id,
        'payroll_employee_record_id' => $record->id,
    ]);

    return [$company, $user, $employee, $period, $record, $line, $adjustment];
}

test('closed payroll rejects recalculation and manual adjustment without changing the record', function () {
    [$company, , , $period, $record] = closedPayrollFixture();
    $before = $record->fresh()->toArray();

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate")
        ->assertStatus(409)
        ->assertJsonPath('error', 'payroll_period_closed');

    $this->postJson("/api/companies/{$company->id}/payroll-employee-records/{$record->id}/manual-adjustments", [
        'new_value' => 2750,
        'direction' => 'addition',
        'reason' => 'Should remain rejected',
    ])->assertStatus(409)->assertJsonPath('error', 'payroll_period_closed');

    expect($record->fresh()->toArray())->toEqual($before);
});

test('model updates and deletes cannot mutate closed payroll records or their lines', function () {
    [, , , $period, $record, $line, $adjustment] = closedPayrollFixture();
    $recordBefore = $record->fresh()->toArray();
    $lineBefore = $line->fresh()->toArray();
    $adjustmentBefore = $adjustment->fresh()->toArray();

    $record->net_amount = '1.00';
    expect(fn () => $record->save())->toThrow(PayrollLockedException::class);
    expect(fn () => $record->delete())->toThrow(PayrollLockedException::class);

    $line->amount = '1.00';
    expect(fn () => $line->save())->toThrow(PayrollLockedException::class);
    expect(fn () => $line->delete())->toThrow(PayrollLockedException::class);

    $adjustment->reason = 'changed';
    expect(fn () => $adjustment->save())->toThrow(PayrollLockedException::class);
    expect(fn () => $adjustment->delete())->toThrow(PayrollLockedException::class);

    $period->currency = 'EUR';
    expect(fn () => $period->save())->toThrow(PayrollLockedException::class);
    expect(fn () => $period->delete())->toThrow(PayrollLockedException::class);

    expect($record->fresh()->toArray())->toEqual($recordBefore)
        ->and($line->fresh()->toArray())->toEqual($lineBefore)
        ->and($adjustment->fresh()->toArray())->toEqual($adjustmentBefore)
        ->and($period->fresh()->currency)->toBe('USD');
});

test('model-level reopen cannot bypass the distinct authorization and audit requirements', function () {
    [, , , $period] = closedPayrollFixture();

    $period->status = 'open';
    $period->reopened_by_user_id = auth()->id();
    $period->reopened_at = now();
    $period->reopen_reason = 'attempt without reopen permission';

    expect(fn () => $period->save())->toThrow(PayrollLockedException::class);
    expect($period->fresh()->status->value)->toBe('closed');
});
