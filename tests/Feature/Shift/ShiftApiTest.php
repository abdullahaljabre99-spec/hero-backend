<?php

use App\Domain\Company\Models\Company;
use App\Domain\Shift\Models\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a shift can be created under a company', function () {
    $actor = actingUser();
    $company = Company::factory()->create();

    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);

    $response = $this->postJson("/api/companies/{$company->id}/shifts", [
        'name' => 'Morning Shift',
        'code' => 'MORN',
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
        'workdays' => [1, 2, 3, 4, 5],
    ]);

    $response->assertStatus(201);

    $this->assertDatabaseHas('shifts', [
        'company_id' => $company->id,
        'code' => 'MORN',
    ]);
});

test('shift code must be unique per company but may repeat across companies', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    Shift::factory()->for($companyA)->create([
        'code' => 'MORN',
    ]);

    // First user operates in company B.
    $actorB = actingUser();

    joinCompany($actorB, $companyB);
    grantAttendanceAccess($actorB, $companyB);

    $this->postJson("/api/companies/{$companyB->id}/shifts", [
        'name' => 'Morning',
        'code' => 'MORN',
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
        'workdays' => [1],
    ])->assertStatus(201);

    // Use a separate user for company A because permissions
    // and role assignments are scoped to their company.
    $actorA = actingUser();

    joinCompany($actorA, $companyA);
    grantAttendanceAccess($actorA, $companyA);

    $this->postJson("/api/companies/{$companyA->id}/shifts", [
        'name' => 'Dup',
        'code' => 'MORN',
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
        'workdays' => [1],
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['code']);
});

test('a shift from another company is not reachable', function () {
    $actor = actingUser();

    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    joinCompany($actor, $companyA);
    grantAttendanceAccess($actor, $companyA);

    $shift = Shift::factory()->for($companyB)->create();

    $this->getJson(
        "/api/companies/{$companyA->id}/shifts/{$shift->id}"
    )->assertStatus(404);
});

test('deleting a shift soft-deletes it, preserving the row', function () {
    $actor = actingUser();

    $company = Company::factory()->create();

    joinCompany($actor, $company);
    grantAttendanceAccess($actor, $company);

    $shift = Shift::factory()->for($company)->create();

    $this->deleteJson(
        "/api/companies/{$company->id}/shifts/{$shift->id}"
    )->assertStatus(204);

    $this->assertSoftDeleted('shifts', [
        'id' => $shift->id,
    ]);
});

test('an overnight shift is correctly identified', function () {
    $shift = Shift::factory()->overnight()->create();

    expect($shift->crossesMidnight())->toBeTrue();
});
