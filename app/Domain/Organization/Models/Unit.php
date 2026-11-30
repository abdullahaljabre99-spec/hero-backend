<?php

namespace App\Domain\Organization\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\UnitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Unit is a real, first-class entity in the organization hierarchy
 * (Company -> Branch -> Department -> Section -> Unit -> Job -> Employee),
 * per docs/DECISIONS.md ADR-5. It is not yet a data-scope dimension (see
 * App\Domain\Organization\Models\DataScopeType), only an organizational one.
 */
class Unit extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<UnitFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return UnitFactory::new();
    }

    protected $fillable = [
        'company_id',
        'section_id',
        'name',
        'code',
        'status',
    ];

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(Job::class);
    }
}
