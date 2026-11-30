<?php

namespace App\Domain\FinancialRequest\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\RepaymentPlanAdjustmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/DATABASE.md §33 "formal adjustment operation" (ADR-33). Append-only. */
class RepaymentPlanAdjustment extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<RepaymentPlanAdjustmentFactory> */
    use HasFactory;

    public const TYPE_RESCHEDULE = 'reschedule';

    public const TYPE_AMOUNT_CHANGE = 'amount_change';

    protected static function newFactory()
    {
        return RepaymentPlanAdjustmentFactory::new();
    }

    protected $fillable = [
        'company_id', 'repayment_plan_id', 'adjustment_type', 'reason',
        'previous_state', 'new_state', 'created_by_user_id',
    ];

    protected $casts = [
        'previous_state' => 'array',
        'new_state' => 'array',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RepaymentPlan::class, 'repayment_plan_id');
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('repayment_plan_adjustments.company_id', $companyId);
    }
}
