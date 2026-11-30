<?php

use App\Domain\Attendance\Models\Holiday;
use App\Domain\Company\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a holiday can be created and listed', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ['holidays.view', 'holidays.manage']);

    $this->postJson("/api/companies/{$company->id}/holidays", [
        'name' => 'National Day',
        'date' => '2026-12-01',
    ])->assertStatus(201);

    $this->getJson("/api/companies/{$company->id}/holidays")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data');
});

test('a holiday can be soft-deleted', function () {
    $actor = actingUser();
    $company = Company::factory()->create();
    joinCompanyWith($actor, $company, ['holidays.view', 'holidays.manage']);
    $holiday = Holiday::factory()->create(['company_id' => $company->id]);

    $this->deleteJson("/api/companies/{$company->id}/holidays/{$holiday->id}")->assertStatus(204);

    $this->assertSoftDeleted('holidays', ['id' => $holiday->id]);
});
