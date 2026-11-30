<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Lifecycle\Concerns\InteractsWithLifecycleRequest;
use App\Domain\Lifecycle\Enums\SalaryChangeTargetScope;
use App\Domain\Lifecycle\Enums\SalaryChangeType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** docs/DATABASE.md §10: the originating operation; per-employee effects are SalaryChange rows. */
class SalaryChangeRequest extends Model
{
    use BelongsToCompany;
    use InteractsWithLifecycleRequest;

    protected $fillable = [
        'company_id', 'change_type', 'percentage', 'target_scope', 'target_department_id',
        'reason', 'effective_date', 'attachment_path',
    ];

    protected $casts = [
        'percentage' => 'decimal:4',
        'change_type' => SalaryChangeType::class,
        'target_scope' => SalaryChangeTargetScope::class,
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('salary_change_requests.company_id', $companyId);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(SalaryChange::class);
    }
}
