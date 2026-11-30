<?php

namespace Database\Seeders;

use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Database\Seeder;

/**
 * Seeds the extensible data-scope vocabulary (docs/DECISIONS.md ADR-5).
 * Only the scopes documented as implemented today are seeded — Unit is
 * deliberately NOT seeded here (it is a real org entity, but not yet an
 * implemented data-scope dimension). Adding it later is a new row, not a
 * migration.
 */
class DataScopeTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            [DataScopeType::COMPANY, 'Company'],
            [DataScopeType::BRANCH, 'Branch'],
            [DataScopeType::DEPARTMENT, 'Department'],
            [DataScopeType::SECTION, 'Section'],
            [DataScopeType::TEAM, 'Team'],
            [DataScopeType::EMPLOYEES_UNDER_MANAGER, 'Employees Under Manager'],
        ];

        foreach ($types as [$key, $label]) {
            DataScopeType::query()->firstOrCreate(
                ['key' => $key],
                ['label' => $label, 'is_active' => true],
            );
        }
    }
}
