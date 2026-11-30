<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Enums\ProbationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/WORKFLOWS.md §19. Append-only decision history; no soft delete. */
class ProbationRecord extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'employee_id', 'start_date', 'planned_end_date', 'actual_end_date', 'status',
        'decided_by_user_id', 'decided_at', 'decision_notes', 'termination_effective_date', 'created_by_user_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'planned_end_date' => 'date',
        'actual_end_date' => 'date',
        'termination_effective_date' => 'date',
        'decided_at' => 'datetime',
        'status' => ProbationStatus::class,
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('probation_records.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
