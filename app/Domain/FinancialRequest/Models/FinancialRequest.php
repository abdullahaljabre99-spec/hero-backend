<?php

namespace App\Domain\FinancialRequest\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use Database\Factories\FinancialRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** docs/DATABASE.md §32 / docs/CLAUDE.md §26. */
class FinancialRequest extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<FinancialRequestFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return FinancialRequestFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'financial_request_type_id',
        'amount',
        'currency',
        'reason',
        'request_date',
        'installments_count',
        'installment_amount',
        'first_installment_date',
        'attachment_path',
        'notes',
        'workflow_instance_id',
        'status',
        'requested_by_user_id',
        'reviewed_by_user_id',
        'reviewed_at',
        'decided_by_user_id',
        'decided_at',
        'decision_reason',
        'disbursed_by_user_id',
        'disbursed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'installment_amount' => 'decimal:2',
        'request_date' => 'date',
        'first_installment_date' => 'date',
        'status' => FinancialRequestStatus::class,
        'reviewed_at' => 'datetime',
        'decided_at' => 'datetime',
        'disbursed_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(FinancialRequestType::class, 'financial_request_type_id');
    }

    public function liability(): HasOne
    {
        return $this->hasOne(Liability::class, 'source_id')->where('source_type', 'financial_request');
    }

    public function repaymentPlan(): HasOne
    {
        return $this->hasOne(RepaymentPlan::class);
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('financial_requests.company_id', $companyId);
    }
}
