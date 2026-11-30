<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Payroll\Services\PayrollLockService;
use Database\Factories\PayrollManualAdjustmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/DATABASE.md §28 "payroll_manual_adjustments": old value, new
 * value, reason, user, date — "Manual adjustment permission is
 * independent and must be audited." No `updated_at` beyond creation;
 * this is an append-only audit record (no update/delete endpoint).
 */
class PayrollManualAdjustment extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PayrollManualAdjustmentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected static function newFactory()
    {
        return PayrollManualAdjustmentFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(static function (self $adjustment): void {
            app(PayrollLockService::class)->assertManualAdjustmentNotLocked($adjustment);
        });
        static::deleting(static function (self $adjustment): void {
            app(PayrollLockService::class)->assertManualAdjustmentNotLocked($adjustment);
        });
    }

    protected $fillable = [
        'company_id',
        'payroll_period_id',
        'payroll_employee_record_id',
        'previous_value',
        'new_value',
        'delta',
        'direction',
        'reason',
        'created_by_user_id',
        'created_at',
    ];

    protected $casts = [
        'previous_value' => 'decimal:2',
        'new_value' => 'decimal:2',
        'delta' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('payroll_manual_adjustments.company_id', $companyId);
    }

    public function employeeRecord(): BelongsTo
    {
        return $this->belongsTo(PayrollEmployeeRecord::class, 'payroll_employee_record_id');
    }
}
