<?php

namespace App\Domain\Attendance\Printing\Models;

use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\AttendancePrintJobFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendancePrintJob extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<AttendancePrintJobFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PRINTING = 'printing';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DEAD = 'dead';

    public const STATUS_UNROUTED = 'unrouted';

    public const STATUS_UNCERTAIN = 'uncertain';

    public const STATUS_CANCELLED = 'cancelled';

    /** Statuses a person may re-queue. `printed` is deliberately absent: a successful print is never repeated. */
    public const RETRYABLE_STATUSES = [
        self::STATUS_FAILED, self::STATUS_DEAD, self::STATUS_UNROUTED, self::STATUS_UNCERTAIN,
    ];

    protected static function newFactory()
    {
        return AttendancePrintJobFactory::new();
    }

    protected $fillable = [
        'company_id', 'raw_movement_id', 'printer_id', 'status', 'attempts', 'max_attempts',
        'next_attempt_at', 'locked_at', 'printed_at', 'last_error_code', 'last_error',
        'manual_retries', 'last_retried_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'next_attempt_at' => 'datetime',
            'locked_at' => 'datetime',
            'printed_at' => 'datetime',
        ];
    }

    public function rawMovement(): BelongsTo
    {
        return $this->belongsTo(AttendanceRawMovement::class, 'raw_movement_id');
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(AttendancePrinter::class, 'printer_id');
    }
}
