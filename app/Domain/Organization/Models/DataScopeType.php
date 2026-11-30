<?php

namespace App\Domain\Organization\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The extensible data-scope dimension vocabulary (docs/DECISIONS.md ADR-5,
 * docs/DATABASE.md §5). This is a platform-level reference table — it is
 * NOT company-owned (no company_id) because it defines which KINDS of
 * scope exist across the whole platform, not who has which scope.
 *
 * Seeded with: company, branch, department, section, team,
 * employees_under_manager. A future "unit" scope is added as a new row
 * here, never a schema change.
 *
 * Actually assigning a scope value to a role/user belongs to Identity &
 * Authorization (Phase 3) and is intentionally not built yet — there is no
 * users/roles relationship on this table.
 */
class DataScopeType extends Model
{
    public const COMPANY = 'company';

    public const BRANCH = 'branch';

    public const DEPARTMENT = 'department';

    public const SECTION = 'section';

    public const TEAM = 'team';

    public const EMPLOYEES_UNDER_MANAGER = 'employees_under_manager';

    protected $fillable = [
        'key',
        'label',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
