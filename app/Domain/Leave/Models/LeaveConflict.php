<?php

namespace App\Domain\Leave\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * docs/MODULES.md §16, docs/WORKFLOWS.md §9/§29: punch-on-approved-leave and
 * overtime-on-approved-leave conflicts must be preserved and explicitly
 * resolved by an authorized user — never silently auto-resolved.
 *
 * @property int $id
 * @property int $company_id
 * @property int $employee_id
 * @property int $leave_request_id
 * @property Carbon $conflict_date
 * @property string $conflict_type
 * @property string $status
 */
class LeaveConflict extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id',
        'employee_id',
        'leave_request_id',
        'conflict_date',
        'conflict_type',
        'related_type',
        'related_id',
        'status',
        'resolution_note',
        'resolved_by_user_id',
        'resolved_at',
    ];

    protected $casts = [
        'conflict_date' => 'date',
        'resolved_at' => 'datetime',
    ];

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where('leave_conflicts.company_id', $companyId);
    }

    public function leaveRequest()
    {
        return $this->belongsTo(LeaveRequest::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
