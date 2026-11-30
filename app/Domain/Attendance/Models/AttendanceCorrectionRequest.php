<?php

namespace App\Domain\Attendance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use Database\Factories\AttendanceCorrectionRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceCorrectionRequest extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<AttendanceCorrectionRequestFactory> */
    use HasFactory;

    public const TYPE_ADD_IN = 'add_in';

    public const TYPE_ADD_OUT = 'add_out';

    public const TYPE_EDIT_IN = 'edit_in';

    public const TYPE_EDIT_OUT = 'edit_out';

    public const TYPE_DELETE_DUPLICATE = 'delete_duplicate';

    public const TYPE_EDIT_DAY_RESULT = 'edit_day_result';

    public const TYPE_CORRECT_SHIFT = 'correct_shift';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_CANCELLED = 'cancelled';

    protected static function newFactory()
    {
        return AttendanceCorrectionRequestFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'date',
        'correction_type',
        'target_movement_id',
        'new_time',
        'reason',
        'attachment_path',
        'notes',
        'status',
        'requested_by_user_id',
        'decided_by_user_id',
        'decided_at',
        'decision_reason',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'new_time' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function targetMovement(): BelongsTo
    {
        return $this->belongsTo(AttendanceRawMovement::class, 'target_movement_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
