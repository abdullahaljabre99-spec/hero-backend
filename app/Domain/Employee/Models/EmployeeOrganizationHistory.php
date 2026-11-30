<?php

namespace App\Domain\Employee\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Database\Factories\EmployeeOrganizationHistoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only record of an employee's organizational change
 * (docs/DATABASE.md §7). Never updated after creation except by the
 * framework's own updated_at touch; there is intentionally no update/
 * delete path exposed anywhere in the Phase 5 API (see
 * EmployeeOrganizationHistoryController, read-only by design).
 */
class EmployeeOrganizationHistory extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<EmployeeOrganizationHistoryFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return EmployeeOrganizationHistoryFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'previous_branch_id',
        'new_branch_id',
        'previous_department_id',
        'new_department_id',
        'previous_section_id',
        'new_section_id',
        'previous_unit_id',
        'new_unit_id',
        'previous_job_id',
        'new_job_id',
        'previous_manager_id',
        'new_manager_id',
        'effective_date',
        'reason',
        'source_operation_id',
        'source_operation_type',
        'actor_user_id',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date:Y-m-d',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function previousBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'previous_branch_id');
    }

    public function newBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'new_branch_id');
    }

    public function previousDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'previous_department_id');
    }

    public function newDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'new_department_id');
    }

    public function previousSection(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'previous_section_id');
    }

    public function newSection(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'new_section_id');
    }

    public function previousUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'previous_unit_id');
    }

    public function newUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'new_unit_id');
    }

    public function previousJob(): BelongsTo
    {
        return $this->belongsTo(Job::class, 'previous_job_id');
    }

    public function newJob(): BelongsTo
    {
        return $this->belongsTo(Job::class, 'new_job_id');
    }

    public function previousManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'previous_manager_id');
    }

    public function newManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'new_manager_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
