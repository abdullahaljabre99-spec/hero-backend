<?php

namespace App\Domain\FinancialRequest\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\RepaymentPlanStatus;
use Database\Factories\RepaymentPlanFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * docs/DATABASE.md §33. CRITICAL RULE (ADR-33): first_installment_date,
 * installment_count, installment_amount must never be updated directly
 * after creation — only through AdjustRepaymentPlanAction, which records
 * a repayment_plan_adjustments row first.
 */
class RepaymentPlan extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<RepaymentPlanFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return RepaymentPlanFactory::new();
    }

    protected $fillable = [
        'company_id', 'employee_id', 'financial_request_id', 'liability_id',
        'first_installment_date', 'installment_count', 'installment_amount',
        'currency', 'status', 'started_at',
    ];

    protected $casts = [
        'first_installment_date' => 'date',
        'installment_amount' => 'decimal:2',
        'status' => RepaymentPlanStatus::class,
        'started_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function financialRequest(): BelongsTo
    {
        return $this->belongsTo(FinancialRequest::class);
    }

    public function liability(): BelongsTo
    {
        return $this->belongsTo(Liability::class);
    }

    public function installments(): HasMany
    {
        return $this->hasMany(RepaymentInstallment::class)->orderBy('sequence');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(RepaymentPlanAdjustment::class);
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('repayment_plans.company_id', $companyId);
    }
}
