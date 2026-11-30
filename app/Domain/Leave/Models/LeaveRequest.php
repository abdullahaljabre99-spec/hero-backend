<?php

namespace App\Domain\Leave\Models;

use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Enums\LeaveRequestStatus;
use App\Domain\Workflow\Models\WorkflowInstance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * docs/DATABASE.md §22. Workflow-bearing, no soft delete (ADR-6). See the
 * migration's docblock for the documented reasoning on why this uses direct
 * status transitions rather than a real WorkflowInstance/WorkflowInstanceStep
 * chain (identical, already-established gap from Phase 5 §8 / Phase 6 §3).
 *
 * @property int $id
 * @property int $company_id
 * @property int $employee_id
 * @property int $leave_type_id
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property bool $half_day_start
 * @property bool $half_day_end
 * @property string $request_unit
 * @property string|null $start_time
 * @property string|null $end_time
 * @property float|null $duration_hours
 * @property float $number_of_days
 * @property string $status
 * @property bool $attendance_effect_applied
 */
class LeaveRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'employee_id',
        'leave_type_id',
        'start_date',
        'end_date',
        'half_day_start',
        'half_day_end',
        'request_unit',
        'start_time',
        'end_time',
        'duration_hours',
        'number_of_days',
        'balance_before',
        'balance_after_projected',
        'reason',
        'attachment_path',
        'notes',
        'status',
        'submitted_by_user_id',
        'submitted_at',
        'decided_by_user_id',
        'decided_at',
        'decision_reason',
        'cancelled_by_user_id',
        'cancelled_at',
        'cancellation_reason',
        'attendance_effect_applied',
        'attendance_effect_applied_at',
        'workflow_instance_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'half_day_start' => 'boolean',
        'half_day_end' => 'boolean',
        'duration_hours' => 'decimal:2',
        'number_of_days' => 'decimal:2',
        'balance_before' => 'decimal:2',
        'balance_after_projected' => 'decimal:2',
        'status' => LeaveRequestStatus::class,
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'attendance_effect_applied' => 'boolean',
        'attendance_effect_applied_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('leave_requests.company_id', $companyId);
    }

    public function leaveType()
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workflowInstance(): BelongsTo
    {
        return $this->belongsTo(WorkflowInstance::class, 'workflow_instance_id');
    }

    public function conflicts()
    {
        return $this->hasMany(LeaveConflict::class);
    }

    public function isPending(): bool
    {
        return $this->status === LeaveRequestStatus::Pending;
    }

    public function isApproved(): bool
    {
        return $this->status === LeaveRequestStatus::Approved;
    }

    /**
     * Every calendar date covered by the request, inclusive. Used by
     * LeaveAttendanceIntegrationService to know which attendance_daily_results
     * rows to touch. Does not itself decide working-day/weekend/holiday
     * exclusion — that is LeaveWorkingDaysCalculator's job when computing
     * number_of_days at submission time.
     *
     * @return Collection<int, Carbon>
     */
    public function coveredDates(): Collection
    {
        $dates = collect();
        $cursor = $this->start_date->copy();

        while ($cursor->lte($this->end_date)) {
            $dates->push($cursor->copy());
            $cursor->addDay();
        }

        return $dates;
    }
}
