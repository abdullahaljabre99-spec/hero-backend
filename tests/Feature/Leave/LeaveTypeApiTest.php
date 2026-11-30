<?php

use App\Domain\Company\Models\Company;
use App\Domain\Leave\Models\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\LeaveTestSupport;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->user = LeaveTestSupport::actingAsUserForCompany($this->company->id);
    grantPermissions($this->user, $this->company, ['leave.types.view', 'leave.types.manage']);
});

it('creates a leave type via the API', function () {
    $response = $this->postJson("/api/companies/{$this->company->id}/leave-types", [
        'name' => 'Annual Leave',
        'code' => 'ANNUAL',
        'annual_entitlement_days' => 21,
        'accrual_method' => 'annual_grant',
        'carryover_rule' => 'capped',
        'carryover_max_days' => 5,
        'minimum_request_days' => 0.5,
        'renewal_behavior' => 'calendar_year',
    ]);

    $response->assertStatus(201);
    $response->assertJsonPath('data.code', 'ANNUAL');

    expect(LeaveType::forCompany($this->company->id)->where('code', 'ANNUAL')->exists())->toBeTrue();
});

it('rejects a duplicate leave type code within the same company', function () {
    LeaveType::factory()->create(['company_id' => $this->company->id, 'code' => 'ANNUAL']);

    $response = $this->postJson("/api/companies/{$this->company->id}/leave-types", [
        'name' => 'Annual Leave 2',
        'code' => 'ANNUAL',
        'annual_entitlement_days' => 21,
        'accrual_method' => 'annual_grant',
        'carryover_rule' => 'none',
        'minimum_request_days' => 0.5,
        'renewal_behavior' => 'calendar_year',
    ]);

    $response->assertStatus(422);
});

it('allows the same leave type code to be reused by a different company', function () {
    LeaveType::factory()->create(['company_id' => $this->otherCompany->id, 'code' => 'ANNUAL']);

    $response = $this->postJson("/api/companies/{$this->company->id}/leave-types", [
        'name' => 'Annual Leave',
        'code' => 'ANNUAL',
        'annual_entitlement_days' => 21,
        'accrual_method' => 'annual_grant',
        'carryover_rule' => 'none',
        'minimum_request_days' => 0.5,
        'renewal_behavior' => 'calendar_year',
    ]);

    $response->assertStatus(201);
});

it('returns 404 for a leave type belonging to another company', function () {
    $foreignType = LeaveType::factory()->create(['company_id' => $this->otherCompany->id]);

    $response = $this->getJson("/api/companies/{$this->company->id}/leave-types/{$foreignType->id}");

    $response->assertStatus(404);
});

it('lists only the requesting company\'s leave types', function () {
    LeaveType::factory()->count(2)->create(['company_id' => $this->company->id]);
    LeaveType::factory()->count(3)->create(['company_id' => $this->otherCompany->id]);

    $response = $this->getJson("/api/companies/{$this->company->id}/leave-types");

    $response->assertStatus(200);
    expect($response->json('data'))->toHaveCount(2);
});

it('deactivates a leave type via soft delete rather than hard-deleting it', function () {
    $type = LeaveType::factory()->create(['company_id' => $this->company->id]);

    $response = $this->deleteJson("/api/companies/{$this->company->id}/leave-types/{$type->id}");

    $response->assertStatus(200);
    expect(LeaveType::withTrashed()->find($type->id))->not->toBeNull();
    expect(LeaveType::find($type->id))->toBeNull();
});
