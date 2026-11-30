<?php

namespace App\Domain\Overtime\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use Database\Factories\OvertimeAssignmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * docs/DATABASE.md §23 "overtime_assignments". Manager-created,
 * HR-approved assignment — no soft delete (ADR-6). See the migration's
 * docblock for why this uses direct status transitions rather than a real
 * WorkflowInstance/WorkflowInstanceStep chain (identical, already-
 * established gap from leave_requests, Phase 7).
 *
 * @property int $id
 * @property int $company_id
 * @property int $employee_id
 * @property Carbon $date
 * @property string $start_time
 * @property string $end_time
 * @property int $expected_minutes
 * @property string $status
 */
class OvertimeAssignment extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<OvertimeAssignmentFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return OvertimeAssignmentFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'date',
        'task',
        'reason',
        'start_time',
        'end_time',
        'expected_minutes',
        'notes',
        'attachment_path',
        'status',
        'assigned_by_user_id',
        'submitted_at',
        'decided_by_user_id',
        'decided_at',
        'decision_reason',
        'cancelled_by_user_id',
        'cancelled_at',
        'cancellation_reason',
        'workflow_instance_id',
    ];

    protected $casts = [
        'date' => 'date',
        'expected_minutes' => 'integer',
        'status' => OvertimeAssignmentStatus::class,
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('overtime_assignments.company_id', $companyId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function result(): HasOne
    {
        return $this->hasOne(OvertimeResult::class);
    }

    public function isPendingHr(): bool
    {
        return $this->status === OvertimeAssignmentStatus::PendingHr;
    }

    public function isApproved(): bool
    {
        return $this->status === OvertimeAssignmentStatus::Approved;
    }
}
