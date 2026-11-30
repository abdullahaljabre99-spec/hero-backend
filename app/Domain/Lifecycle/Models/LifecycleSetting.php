<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Company-configurable lifecycle policy (ADR-7/12 pattern; ADR-38). */
class LifecycleSetting extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'contract_expiry_warning_days', 'document_expiry_warning_days',
        'probation_warning_days', 'probation_default_duration_days', 'allow_probation_termination',
    ];

    protected $casts = [
        'allow_probation_termination' => 'boolean',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('lifecycle_settings.company_id', $companyId);
    }
}
