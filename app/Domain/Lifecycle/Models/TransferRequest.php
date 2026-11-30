<?php

namespace App\Domain\Lifecycle\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Concerns\InteractsWithLifecycleRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** docs/WORKFLOWS.md §15. `new_*` NULL = unchanged dimension. */
class TransferRequest extends Model
{
    use BelongsToCompany;
    use InteractsWithLifecycleRequest;

    /** Organizational dimensions a transfer may change (docs/WORKFLOWS.md §15). */
    public const DIMENSIONS = ['branch', 'department', 'section', 'job', 'manager'];

    protected $fillable = [
        'company_id', 'employee_id',
        'previous_branch_id', 'new_branch_id',
        'previous_department_id', 'new_department_id',
        'previous_section_id', 'new_section_id',
        'previous_job_id', 'new_job_id',
        'previous_manager_id', 'new_manager_id',
        'effective_date', 'reason',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('transfer_requests.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
