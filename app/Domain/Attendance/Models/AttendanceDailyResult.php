<?php

namespace App\Domain\Attendance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Employee\Models\Employee;
use App\Domain\Shift\Models\Shift;
use Carbon\Carbon;
use Database\Factories\AttendanceDailyResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceDailyResult extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<AttendanceDailyResultFactory> */
    use HasFactory;

    public const STATUS_PRESENT = 'present';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_POTENTIAL_ABSENCE = 'potential_absence';

    public const STATUS_HOLIDAY = 'holiday';

    public const STATUS_WEEKLY_HOLIDAY = 'weekly_holiday';

    protected static function newFactory()
    {
        return AttendanceDailyResultFactory::new();
    }

    protected $fillable = [
        'company_id',
        'employee_id',
        'date',
        'shift_id',
        'first_in',
        'first_out',
        'second_in',
        'second_out',
        'work_minutes',
        'late_minutes',
        'early_exit_minutes',
        'overtime_candidate_minutes',
        'day_status',
        'notes',
        'calculation_version',
        'conflict_status',
        'calculated_at',
    ];

    public function setDateAttribute($value): void
    {
        $this->attributes['date'] = Carbon::parse($value)->toDateString();
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'first_in' => 'datetime',
            'first_out' => 'datetime',
            'second_in' => 'datetime',
            'second_out' => 'datetime',
            'calculated_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function exceptions(): HasMany
    {
        return $this->hasMany(AttendanceException::class);
    }
}
