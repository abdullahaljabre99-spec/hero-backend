<?php

namespace App\Domain\Termination\Models;

use App\Domain\Employee\Models\Employee;
use App\Domain\Termination\Concerns\ScopedToCompany;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Historical business record (never deleted). */
class TerminationCase extends Model
{
    use ScopedToCompany;

    protected $fillable = [
        'company_id', 'employee_id', 'termination_reason_id', 'status', 'request_date', 'effective_date', 'notes',
        'workflow_instance_id', 'employee_status_at_initiation', 'manager_employee_id', 'open_employee_key',
        'created_by_user_id', 'submitted_at', 'rejected_by_user_id', 'rejected_at', 'rejection_reason',
        'cancelled_by_user_id', 'cancelled_at', 'closed_by_user_id', 'closed_at', 'final_employee_status',
    ];

    protected function casts(): array
    {
        return [
            'status' => TerminationCaseStatus::class,
            'request_date' => 'date',
            'effective_date' => 'date',
            'submitted_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function reason(): BelongsTo
    {
        return $this->belongsTo(TerminationReason::class, 'termination_reason_id')->withoutGlobalScopes();
    }

    public function clearanceItems(): HasMany
    {
        return $this->hasMany(ClearanceItem::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function conflicts(): HasMany
    {
        return $this->hasMany(TerminationOpenRequestConflict::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TerminationCaseEvent::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function settlement(): HasOne
    {
        return $this->hasOne(FinalSettlement::class)->withoutGlobalScopes();
    }
}
