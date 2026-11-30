<?php

namespace App\Domain\Employee\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Identity\Models\User;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The CURRENT organizational snapshot for an employee
 * (docs/DATABASE.md §6). Historical changes live in
 * EmployeeOrganizationHistory and must never be inferred by diffing this
 * row over time — see TransferEmployeeAction.
 */
class Employee extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return EmployeeFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_number',
        'first_name',
        'last_name',
        'identity_number',
        'father_name',
        'mother_name',
        'phone_number',
        'status',
        'employee_category',
        'branch_id',
        'department_id',
        'section_id',
        'unit_id',
        'job_id',
        'manager_id',
        'hire_date',
        'work_start_date',
        'current_salary',
        'salary_currency',
        'probation_start_date',
        'probation_end_date',
        'termination_date',
    ];

    protected function casts(): array
    {
        return [
            'hire_date' => 'date',
            'work_start_date' => 'date',
            'probation_start_date' => 'date',
            'probation_end_date' => 'date',
            'termination_date' => 'date',
            'current_salary' => 'decimal:2',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class, 'job_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'manager_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(Employee::class, 'manager_id');
    }

    /**
     * Inverse of the existing users.employee_id column
     * (App\Domain\Identity\Models\User). Deliberately a plain hasOne, not
     * hasOne-or-fail: not every employee has a user account
     * (docs/CLAUDE.md §7).
     */
    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'employee_id');
    }

    public function organizationHistories(): HasMany
    {
        return $this->hasMany(EmployeeOrganizationHistory::class);
    }
}
