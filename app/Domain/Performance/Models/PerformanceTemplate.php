<?php

namespace App\Domain\Performance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PerformanceTemplate extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'description', 'self_assessment_enabled', 'is_active'];

    protected $casts = ['self_assessment_enabled' => 'boolean', 'is_active' => 'boolean'];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('performance_templates.company_id', $companyId);
    }

    public function criteria(): HasMany
    {
        return $this->hasMany(PerformanceCriterion::class, 'template_id')->orderBy('sort_order')->orderBy('id');
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(PerformanceEvaluation::class, 'template_id');
    }
}
