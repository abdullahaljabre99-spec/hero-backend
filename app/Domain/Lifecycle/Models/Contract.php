<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\ContractStatus;
use Database\Factories\ContractFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/DATABASE.md §8. Historical record: no soft delete (ADR-6). */
class Contract extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return ContractFactory::new();
    }

    protected $fillable = [
        'company_id', 'employee_id', 'contract_type', 'start_date', 'end_date',
        'salary_amount', 'salary_currency', 'status', 'file_reference', 'notes',
        'replaced_by_contract_id', 'created_by_user_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'salary_amount' => 'decimal:2',
        'status' => ContractStatus::class,
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('contracts.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_contract_id');
    }
}
