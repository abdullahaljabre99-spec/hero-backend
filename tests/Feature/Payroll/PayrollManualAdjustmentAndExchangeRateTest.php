<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\ExchangeRate;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function adjustmentUser(Company $company): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    grantPermission($user, 'payroll.manual_adjustments.manage', $company->id);
    grantPermission($user, 'payroll.exchange_rates.manage', $company->id);

    return $user;
}

test('a manual adjustment cannot be created against a closed payroll period', function () {
    $company = Company::factory()->create();
    adjustmentUser($company);

    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $period = PayrollPeriod::factory()->closed()->create(['company_id' => $company->id]);
    $record = PayrollEmployeeRecord::factory()->create([
        'company_id' => $company->id,
        'payroll_period_id' => $period->id,
        'employee_id' => $employee->id,
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-employee-records/{$record->id}/manual-adjustments", [
        'new_value' => 50,
        'direction' => 'addition',
        'reason' => 'Should not be allowed on a closed period.',
    ]);

    $response->assertStatus(409)->assertJsonPath('error', 'payroll_period_closed');
});

test('a manual adjustment requires a reason', function () {
    $company = Company::factory()->create();
    adjustmentUser($company);

    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $period = PayrollPeriod::factory()->create(['company_id' => $company->id]);
    $record = PayrollEmployeeRecord::factory()->create([
        'company_id' => $company->id,
        'payroll_period_id' => $period->id,
        'employee_id' => $employee->id,
    ]);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-employee-records/{$record->id}/manual-adjustments", [
        'new_value' => 50,
        'direction' => 'addition',
    ]);

    $response->assertStatus(422);
});

test('exchange rates are append-only: recording a new rate for the same currency pair adds a row rather than updating one', function () {
    $company = Company::factory()->create();
    adjustmentUser($company);

    $this->postJson("/api/companies/{$company->id}/exchange-rates", [
        'source_currency' => 'EUR',
        'target_currency' => 'USD',
        'rate' => 1.05,
        'effective_date' => '2026-01-01',
    ])->assertStatus(201);

    $this->postJson("/api/companies/{$company->id}/exchange-rates", [
        'source_currency' => 'EUR',
        'target_currency' => 'USD',
        'rate' => 1.10,
        'effective_date' => '2026-02-01',
    ])->assertStatus(201);

    $this->assertDatabaseCount('exchange_rates', 2);

    $latest = ExchangeRate::forCompany($company->id)
        ->where('source_currency', 'EUR')->where('target_currency', 'USD')
        ->orderByDesc('effective_date')->first();

    expect((string) $latest->rate)->toBe('1.100000');
});

test('exchange rate source and target currency must differ', function () {
    $company = Company::factory()->create();
    adjustmentUser($company);

    $response = $this->postJson("/api/companies/{$company->id}/exchange-rates", [
        'source_currency' => 'USD',
        'target_currency' => 'USD',
        'rate' => 1,
        'effective_date' => '2026-01-01',
    ]);

    $response->assertStatus(422);
});
