<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Payroll\Services\PayrollLockService;
use App\Domain\Payroll\Support\Money;
use Database\Factories\PayrollLineFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * docs/DATABASE.md §27 "payroll_lines" — one row per material component,
 * so the final number can be explained. No soft delete (ADR-6).
 */
class PayrollLine extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PayrollLineFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return PayrollLineFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(static function (self $line): void {
            app(PayrollLockService::class)->assertLineNotLocked($line);
        });
        static::deleting(static function (self $line): void {
            app(PayrollLockService::class)->assertLineNotLocked($line);
        });
    }

    protected $fillable = [
        'company_id',
        'payroll_employee_record_id',
        'source_type',
        'source_id',
        'payroll_component_id',
        'description',
        'direction',
        'amount',
        'currency',
        'amount_in_period_currency',
        'exchange_rate',
        'exchange_rate_source',
        'calculation_metadata',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_in_period_currency' => 'decimal:2',
        'exchange_rate' => 'decimal:6',
        'calculation_metadata' => 'array',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('payroll_lines.company_id', $companyId);
    }

    public function employeeRecord(): BelongsTo
    {
        return $this->belongsTo(PayrollEmployeeRecord::class, 'payroll_employee_record_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class, 'payroll_component_id');
    }

    /** Signed amount in period currency: positive for additions, negative for deductions. */
    public function signedAmount(): string
    {
        return $this->direction === 'deduction'
            ? Money::mul($this->amount_in_period_currency, -1)
            : (string) $this->amount_in_period_currency;
    }
}
