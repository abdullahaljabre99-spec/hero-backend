<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollComponent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function componentUser(Company $company): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    grantPermission($user, 'payroll.components.manage', $company->id);

    return $user;
}

test('creating a fixed component requires a fixed_amount', function () {
    $company = Company::factory()->create();
    componentUser($company);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-components", [
        'name' => 'Meal Allowance',
        'code' => 'meal',
        'type' => 'addition',
        'amount_type' => 'fixed',
    ]);

    $response->assertStatus(422)->assertJsonPath('error', 'payroll_invalid_component_amount');
});

test('creating a percentage component requires a percentage_value', function () {
    $company = Company::factory()->create();
    componentUser($company);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-components", [
        'name' => 'Commission',
        'code' => 'commission',
        'type' => 'addition',
        'amount_type' => 'percentage',
    ]);

    $response->assertStatus(422)->assertJsonPath('error', 'payroll_invalid_component_amount');
});

test('component codes are unique per company', function () {
    $company = Company::factory()->create();
    componentUser($company);
    PayrollComponent::factory()->create(['company_id' => $company->id, 'code' => 'transport']);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-components", [
        'name' => 'Transport (dup)',
        'code' => 'transport',
        'type' => 'addition',
        'amount_type' => 'fixed',
        'fixed_amount' => 50,
    ]);

    $response->assertStatus(422)->assertJsonPath('error', 'payroll_component_code_exists');
});

test('deactivating a component sets status to inactive rather than deleting it', function () {
    $company = Company::factory()->create();
    componentUser($company);
    $component = PayrollComponent::factory()->create(['company_id' => $company->id]);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-components/{$component->id}/deactivate");

    $response->assertStatus(200)->assertJsonPath('data.status', 'inactive');
    $this->assertDatabaseHas('payroll_components', ['id' => $component->id, 'status' => 'inactive']);
});

test('a user without payroll.components.manage cannot create a component', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-components", [
        'name' => 'Meal Allowance',
        'code' => 'meal',
        'type' => 'addition',
        'amount_type' => 'fixed',
        'fixed_amount' => 20,
    ]);

    $response->assertStatus(403);
});

test('creating a component persists all calculation and display fields', function () {
    $company = Company::factory()->create();
    componentUser($company);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-components", [
        'name' => 'Housing Allowance',
        'code' => 'housing',
        'type' => 'addition',
        'amount_type' => 'percentage',
        'percentage_value' => 10,
        'category' => 'allowance',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'show_on_payslip' => true,
        'affects_gross' => true,
        'affects_net' => false,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.code', 'housing')
        ->assertJsonPath('data.category', 'allowance')
        ->assertJsonPath('data.start_date', '2026-11-01')
        ->assertJsonPath('data.end_date', '2026-11-30')
        ->assertJsonPath('data.show_on_payslip', true)
        ->assertJsonPath('data.affects_gross', true)
        ->assertJsonPath('data.affects_net', false);

    $this->assertDatabaseHas('payroll_components', [
        'company_id' => $company->id,
        'code' => 'housing',
        'percentage_value' => 10,
        'show_on_payslip' => 1,
        'affects_gross' => 1,
        'affects_net' => 0,
    ]);
});

test('end date cannot precede start date', function () {
    $company = Company::factory()->create();
    componentUser($company);

    $response = $this->postJson("/api/companies/{$company->id}/payroll-components", [
        'name' => 'Invalid Dates',
        'code' => 'invalid_dates',
        'type' => 'deduction',
        'amount_type' => 'fixed',
        'fixed_amount' => 10,
        'start_date' => '2026-11-30',
        'end_date' => '2026-11-01',
    ]);

    $response->assertStatus(422);
});
