<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Exceptions\PayrollLockedException;
use Database\Factories\PayrollPeriodFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/DATABASE.md §25 "payroll_periods". No soft delete (ADR-6).
 */
class PayrollPeriod extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PayrollPeriodFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return PayrollPeriodFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(static function (self $period): void {
            if ($period->getRawOriginal('status') !== PayrollPeriodStatus::Closed->value) {
                return;
            }

            // Closed payroll may only be corrected through the retroactive
            // adjustment flow; no direct model update can reopen or edit it.
            throw PayrollLockedException::closedPeriod();
        });

        static::deleting(function (self $period): void {
            if ($period->isLocked()) {
                throw PayrollLockedException::closedPeriod();
            }
        });
    }

    protected $fillable = [
        'company_id',
        'period_label',
        'start_date',
        'end_date',
        'payment_date',
        'currency',
        'status',
        'created_by_user_id',
        'submitted_by_user_id',
        'submitted_at',
        'approved_by_user_id',
        'approved_at',
        'closed_by_user_id',
        'closed_at',
        'reopened_by_user_id',
        'reopened_at',
        'reopen_reason',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'payment_date' => 'date',
        'status' => PayrollPeriodStatus::class,
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('payroll_periods.company_id', $companyId);
    }

    public function employeeRecords(): HasMany
    {
        return $this->hasMany(PayrollEmployeeRecord::class);
    }

    public function isLocked(): bool
    {
        $status = $this->status instanceof PayrollPeriodStatus ? $this->status : PayrollPeriodStatus::from($this->status);

        return $status->isLocked();
    }
}
