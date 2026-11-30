<?php

namespace App\Domain\Attendance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Organization\Models\Branch;
use Database\Factories\AttendanceRawMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable source record (docs/DATABASE.md §15, docs/CLAUDE.md §12).
 * Deliberately has no update()/delete() call anywhere in the Phase 6
 * codebase and no API route exposes either verb for this resource — see
 * AttendanceRawMovementController (index/store only).
 */
class AttendanceRawMovement extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<AttendanceRawMovementFactory> */
    use HasFactory;

    protected static function newFactory()
    {
        return AttendanceRawMovementFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'employee_number',
        'device_id',
        'branch_id',
        'occurred_at',
        'movement_type',
        'source',
        'external_event_id',
        'raw_payload',
        'status',
        'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'imported_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'device_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
