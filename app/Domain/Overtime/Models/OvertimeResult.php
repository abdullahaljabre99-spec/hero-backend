<?php

namespace App\Domain\Overtime\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Overtime\Enums\OvertimeResultStatus;
use App\Domain\Shift\Models\Shift;
use Database\Factories\OvertimeResultFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * docs/DATABASE.md §23 "overtime_results" — actual evidence/calculation,
 * hours approval, payroll-readiness state for one OvertimeAssignment.
 * No soft delete (ADR-6). See PHASE_8_IMPLEMENTATION_REPORT.md for the
 * documented Phase 8/9 boundary (this never reaches paid/closed).
 *
 * @property int $id
 * @property int $company_id
 * @property int $overtime_assignment_id
 * @property int $employee_id
 * @property Carbon $date
 * @property int|null $actual_minutes
 * @property int|null $approved_minutes
 * @property string $status
 */
class OvertimeResult extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<OvertimeResultFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return OvertimeResultFactory::new();
    }

    protected $fillable = [
        'company_id',
        'overtime_assignment_id',
        'employee_id',
        'date',
        'shift_id',
        'attendance_daily_result_id',
        'expected_minutes',
        'actual_minutes',
        'approved_minutes',
        'day_type',
        'calculation_method',
        'calculation_version',
        'status',
        'calculated_at',
        'hours_decided_by_user_id',
        'hours_decided_at',
        'rejection_reason',
        'payroll_ready_at',
    ];

    protected $casts = [
        'date' => 'date',
        'expected_minutes' => 'integer',
        'actual_minutes' => 'integer',
        'approved_minutes' => 'integer',
        'calculation_version' => 'integer',
        'status' => OvertimeResultStatus::class,
        'calculated_at' => 'datetime',
        'hours_decided_at' => 'datetime',
        'payroll_ready_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('overtime_results.company_id', $companyId);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(OvertimeAssignment::class, 'overtime_assignment_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
