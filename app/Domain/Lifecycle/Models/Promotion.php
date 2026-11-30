<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Concerns\InteractsWithLifecycleRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/DATABASE.md §11. */
class Promotion extends Model
{
    use BelongsToCompany;
    use InteractsWithLifecycleRequest;

    protected $fillable = [
        'company_id', 'employee_id', 'previous_job_id', 'new_job_id', 'previous_level', 'new_level',
        'previous_salary', 'new_salary', 'salary_currency', 'effective_date', 'reason',
        'position_effective_date', 'salary_effective_date',
    ];

    protected $casts = [
        'previous_salary' => 'decimal:2',
        'new_salary' => 'decimal:2',
        'position_effective_date' => 'date',
        'salary_effective_date' => 'date',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('promotions.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
