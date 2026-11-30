<?php

use App\Domain\Organization\Models\DataScopeType;
use Database\Seeders\DataScopeTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the data scope type seeder populates the documented extensible scope vocabulary', function () {
    (new DataScopeTypeSeeder)->run();

    $keys = DataScopeType::query()->pluck('key')->all();

    expect($keys)->toEqualCanonicalizing([
        DataScopeType::COMPANY,
        DataScopeType::BRANCH,
        DataScopeType::DEPARTMENT,
        DataScopeType::SECTION,
        DataScopeType::TEAM,
        DataScopeType::EMPLOYEES_UNDER_MANAGER,
    ]);

    // Unit is deliberately NOT seeded yet (ADR-5): it is a real org entity
    // but not yet an implemented data-scope dimension.
    expect($keys)->not->toContain('unit');
});

test('the seeder is idempotent', function () {
    (new DataScopeTypeSeeder)->run();
    (new DataScopeTypeSeeder)->run();

    expect(DataScopeType::query()->count())->toBe(6);
});
