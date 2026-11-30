<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADR-36: per-closed-period trace of a salary-affecting operation. */
class LifecyclePayrollImpact extends Model
{
    use BelongsToCompany;

    public const SOURCE_SALARY_CHANGE = 'salary_change';

    public const SOURCE_PROMOTION = 'promotion';

    /** Source type written onto the retroactive adjustment; its source_id is this row's id. */
    public const RETROACTIVE_SOURCE_TYPE = 'lifecycle_payroll_impact';

    protected $fillable = [
        'company_id', 'employee_id', 'source_type', 'source_id', 'payroll_period_id',
        'retroactive_adjustment_id', 'salary_currency', 'old_salary', 'new_salary',
        'period_currency', 'fraction', 'amount', 'direction',
    ];

    protected $casts = [
        'old_salary' => 'decimal:2',
        'new_salary' => 'decimal:2',
        'fraction' => 'decimal:6',
        'amount' => 'decimal:2',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('lifecycle_payroll_impacts.company_id', $companyId);
    }

    public function retroactiveAdjustment(): BelongsTo
    {
        return $this->belongsTo(RetroactiveAdjustment::class);
    }
}
