<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('forCompany scoping never returns another company\'s payroll period or component', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    PayrollPeriod::factory()->create(['company_id' => $companyA->id]);
    $periodB = PayrollPeriod::factory()->create(['company_id' => $companyB->id]);
    $componentB = PayrollComponent::factory()->create(['company_id' => $companyB->id]);

    expect(PayrollPeriod::forCompany($companyA->id)->find($periodB->id))->toBeNull();
    expect(PayrollComponent::forCompany($companyA->id)->find($componentB->id))->toBeNull();
});

test('a user scoped to company A cannot view or act on company B\'s payroll period via the API, even with full permissions in A', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $user = User::factory()->create(['company_id' => $companyA->id]);
    Sanctum::actingAs($user, ['*']);
    grantPermission($user, 'payroll.periods.manage', $companyA->id);
    grantPermission($user, 'payroll.periods.approve', $companyA->id);
    grantPermission($user, 'payroll.periods.close', $companyA->id);

    $periodB = PayrollPeriod::factory()->create(['company_id' => $companyB->id]);

    // Route company (A) does not match the record's real company (B) -> 404 before any permission check even matters.
    $this->getJson("/api/companies/{$companyA->id}/payroll-periods/{$periodB->id}")->assertStatus(404);
    $this->postJson("/api/companies/{$companyA->id}/payroll-periods/{$periodB->id}/calculate")->assertStatus(404);
    $this->postJson("/api/companies/{$companyA->id}/payroll-periods/{$periodB->id}/approve")->assertStatus(404);
});

test('having the right permission only in one company does not grant it in another', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $user = User::factory()->create(['company_id' => $companyA->id]);
    Sanctum::actingAs($user, ['*']);
    grantPermission($user, 'payroll.periods.manage', $companyA->id);

    // Attempting to open a period for company B, while the user's own
    // company_id is A and their permission was only granted for A.
    $response = $this->postJson("/api/companies/{$companyB->id}/payroll-periods", [
        'period_label' => 'Should be forbidden',
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-31',
        'currency' => 'USD',
    ]);

    $response->assertStatus(403);
});

test('a platform admin can act across companies', function () {
    $companyA = Company::factory()->create();
    $user = User::factory()->create(['company_id' => null]);
    Sanctum::actingAs($user, ['*']);
    grantPlatformAdmin($user);

    $response = $this->postJson("/api/companies/{$companyA->id}/payroll-periods", [
        'period_label' => 'Platform admin open',
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'currency' => 'USD',
    ]);

    $response->assertStatus(201);
});
