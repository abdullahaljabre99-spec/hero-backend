<?php

namespace App\Domain\Identity\Models;

use App\Domain\Organization\Models\DataScopeType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Attaches a data-scope restriction to a specific role_permission grant.
 * Reuses Phase 2's DataScopeType vocabulary (docs/DECISIONS.md ADR-5)
 * rather than inventing a parallel scope concept.
 *
 * scope_target_id is nullable: null means the grant applies at the scope
 * TYPE level as a whole (e.g. scope type "company" needs no target — it
 * is the tenant-resolved company itself). When set, data_scope_type_id
 * tells the application which table scope_target_id refers to.
 */
class RolePermissionScope extends Model
{
    protected $fillable = [
        'role_permission_id',
        'data_scope_type_id',
        'scope_target_id',
    ];

    public function rolePermission(): BelongsTo
    {
        return $this->belongsTo(RolePermission::class);
    }

    public function dataScopeType(): BelongsTo
    {
        return $this->belongsTo(DataScopeType::class);
    }
}
