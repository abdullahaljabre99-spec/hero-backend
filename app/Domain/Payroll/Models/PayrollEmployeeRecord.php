<?php

namespace App\Domain\Payroll\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Enums\PayrollEmployeeRecordStatus;
use App\Domain\Payroll\Services\PayrollLockService;
use Database\Factories\PayrollEmployeeRecordFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/DATABASE.md §26 "payroll_runs / payroll_employee_records" — one
 * child record per employee per payroll period. No soft delete (ADR-6).
 * All monetary columns are decimal (docs/CLAUDE.md §47).
 */
class PayrollEmployeeRecord extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<PayrollEmployeeRecordFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return PayrollEmployeeRecordFactory::new();
    }

    protected static function booted(): void
    {
        static::updating(static function (self $record): void {
            app(PayrollLockService::class)->assertRecordNotLocked($record);
        });
        static::deleting(static function (self $record): void {
            app(PayrollLockService::class)->assertRecordNotLocked($record);
        });
    }

    protected $fillable = [
        'company_id',
        'payroll_period_id',
        'employee_id',
        'currency',
        'base_salary_amount',
        'allowances_total',
        'overtime_total',
        'incentives_total',
        'commissions_total',
        'other_additions_total',
        'deductions_total',
        'advances_total',
        'loans_total',
        'gross_amount',
        'net_amount',
        'calculation_version',
        'status',
        'calculated_at',
    ];

    protected $casts = [
        'base_salary_amount' => 'decimal:2',
        'allowances_total' => 'decimal:2',
        'overtime_total' => 'decimal:2',
        'incentives_total' => 'decimal:2',
        'commissions_total' => 'decimal:2',
        'other_additions_total' => 'decimal:2',
        'deductions_total' => 'decimal:2',
        'advances_total' => 'decimal:2',
        'loans_total' => 'decimal:2',
        'gross_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'calculation_version' => 'integer',
        'status' => PayrollEmployeeRecordStatus::class,
        'calculated_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('payroll_employee_records.company_id', $companyId);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollLine::class);
    }

    public function warnings(): HasMany
    {
        return $this->hasMany(PayrollWarning::class);
    }

    public function blockingWarnings(): HasMany
    {
        return $this->warnings()->where('blocks_approval', true)->where('resolved', false);
    }
}
