<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Individual per-employee outcome of a salary change request; executed rows = salary history. */
class SalaryChange extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';

    public const STATUS_EXECUTED = 'executed';

    protected $fillable = [
        'company_id', 'salary_change_request_id', 'employee_id', 'currency', 'old_salary', 'new_salary',
        'percentage', 'effective_date', 'status', 'executed_at',
    ];

    protected $casts = [
        'old_salary' => 'decimal:2',
        'new_salary' => 'decimal:2',
        'percentage' => 'decimal:4',
        'effective_date' => 'date',
        'executed_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('salary_changes.company_id', $companyId);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(SalaryChangeRequest::class, 'salary_change_request_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
