<?php

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\CompanySetting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('company settings can be viewed', function () {
    $actor = actingUser();
    $company = Company::factory()->has(CompanySetting::factory(), 'settings')->create();
    joinCompanyWith($actor, $company, ['company.settings.view', 'company.settings.manage']);

    $response = $this->getJson("/api/companies/{$company->id}/settings");

    $response->assertStatus(200);
    $response->assertJsonPath('data.company_id', $company->id);
});

test('company settings can be updated but only accept global fields', function () {
    $actor = actingUser();
    $company = Company::factory()->has(CompanySetting::factory(), 'settings')->create();
    joinCompanyWith($actor, $company, ['company.settings.view', 'company.settings.manage']);

    $response = $this->patchJson("/api/companies/{$company->id}/settings", [
        'timezone' => 'Europe/Bucharest',
        'default_currency' => 'RON',
    ]);

    $response->assertStatus(200);
    $response->assertJsonPath('data.timezone', 'Europe/Bucharest');
    $response->assertJsonPath('data.default_currency', 'RON');
});

test('an invalid timezone is rejected', function () {
    $actor = actingUser();
    $company = Company::factory()->has(CompanySetting::factory(), 'settings')->create();
    joinCompanyWith($actor, $company, ['company.settings.view', 'company.settings.manage']);

    $response = $this->patchJson("/api/companies/{$company->id}/settings", [
        'timezone' => 'Not/ARealZone',
    ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors(['timezone']);
});
