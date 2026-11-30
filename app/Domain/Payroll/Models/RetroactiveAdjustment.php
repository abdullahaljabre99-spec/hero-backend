<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Enums\RetroactiveAdjustmentStatus;
use Database\Factories\RetroactiveAdjustmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/DATABASE.md §29 "retroactive_adjustments". A separate, append-only
 * financial record: the closed payroll it corrects is never touched
 * (docs/WORKFLOWS.md §22). No soft delete (ADR-6). `source_type` is an
 * open string vocabulary (ADR-27/ADR-29). `amount` is always a positive
 * magnitude; `direction` carries the sign.
 */
class RetroactiveAdjustment extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<RetroactiveAdjustmentFactory> */
    use HasFactory;

    public const DIRECTION_ADDITION = 'addition';

    public const DIRECTION_DEDUCTION = 'deduction';

    public const DIRECTIONS = [self::DIRECTION_ADDITION, self::DIRECTION_DEDUCTION];

    protected static function newFactory()
    {
        return RetroactiveAdjustmentFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'original_period_id',
        'target_open_period_id',
        'source_type',
        'source_id',
        'amount',
        'direction',
        'currency',
        'explanation',
        'status',
        'created_by_user_id',
        'applied_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'status' => RetroactiveAdjustmentStatus::class,
        'applied_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('retroactive_adjustments.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function originalPeriod(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'original_period_id');
    }

    public function targetPeriod(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'target_open_period_id');
    }
}
