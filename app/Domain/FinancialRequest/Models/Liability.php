<?php

namespace App\Domain\FinancialRequest\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use Database\Factories\LiabilityFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** docs/DATABASE.md §32 / docs/MODULES.md §23. */
class Liability extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<LiabilityFactory> */
    use HasFactory;

    public const SOURCE_FINANCIAL_REQUEST = 'financial_request';

    protected static function newFactory()
    {
        return LiabilityFactory::new();
    }

    protected $fillable = [
        'company_id', 'employee_id', 'source_type', 'source_id',
        'original_amount', 'paid_amount', 'remaining_amount', 'currency',
        'status', 'opened_at', 'closed_at',
    ];

    protected $casts = [
        'original_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'remaining_amount' => 'decimal:2',
        'status' => LiabilityStatus::class,
        'opened_at' => 'date',
        'closed_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function repaymentPlan(): HasOne
    {
        return $this->hasOne(RepaymentPlan::class);
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('liabilities.company_id', $companyId);
    }
}
