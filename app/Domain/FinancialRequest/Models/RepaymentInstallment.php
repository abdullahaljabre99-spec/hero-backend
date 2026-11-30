<?php

namespace App\Domain\FinancialRequest\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\FinancialRequest\Enums\RepaymentInstallmentStatus;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollPeriod;
use Database\Factories\RepaymentInstallmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/DATABASE.md §33. */
class RepaymentInstallment extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<RepaymentInstallmentFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return RepaymentInstallmentFactory::new();
    }

    protected $fillable = [
        'company_id', 'repayment_plan_id', 'sequence', 'due_date',
        'expected_amount', 'paid_amount', 'currency',
        'payroll_period_id', 'payroll_line_id', 'status', 'paid_at',
    ];

    protected $casts = [
        'due_date' => 'date',
        'expected_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'status' => RepaymentInstallmentStatus::class,
        'paid_at' => 'datetime',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RepaymentPlan::class, 'repayment_plan_id');
    }

    public function payrollPeriod(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class);
    }

    public function payrollLine(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class);
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('repayment_installments.company_id', $companyId);
    }
}
