<?php

namespace App\Domain\Termination\Concerns;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;

/** Tenant scoping shared by every Phase 13 model: global CompanyScope + explicit forCompany(). */
trait ScopedToCompany
{
    use BelongsToCompany;

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where($this->getTable().'.company_id', $companyId);
    }
}
