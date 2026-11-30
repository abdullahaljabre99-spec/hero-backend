<?php

namespace App\Domain\Company\Concerns;

use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Apply to every Eloquent model that carries a `company_id` column.
 * Registers the CompanyScope global scope (see CompanyScope) and provides
 * the `company()` relationship.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
