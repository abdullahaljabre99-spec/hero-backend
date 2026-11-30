<?php

namespace App\Domain\Attendance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use Database\Factories\AttendanceExceptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceException extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<AttendanceExceptionFactory> */
    use HasFactory;

    public const TYPE_MISSING_IN = 'missing_in';

    public const TYPE_MISSING_OUT = 'missing_out';

    public const TYPE_DUPLICATE_PUNCH = 'duplicate_punch';

    public const TYPE_OUTSIDE_SHIFT = 'outside_shift';

    public const TYPE_POTENTIAL_ABSENCE = 'potential_absence';

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    protected static function newFactory()
    {
        return AttendanceExceptionFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'date',
        'attendance_daily_result_id',
        'exception_type',
        'status',
        'details',
        'resolved_by_user_id',
        'resolved_at',
        'resolution_note',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'resolved_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function dailyResult(): BelongsTo
    {
        return $this->belongsTo(AttendanceDailyResult::class, 'attendance_daily_result_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}
