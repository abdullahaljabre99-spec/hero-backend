<?php

namespace App\Domain\Shift\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Shift extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<ShiftFactory> */
    use HasFactory, SoftDeletes;

    protected static function newFactory()
    {
        return ShiftFactory::new();
    }

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'start_time',
        'end_time',
        'break_minutes',
        'workdays',
        'grace_period_minutes',
        'late_threshold_minutes',
        'early_exit_threshold_minutes',
        'is_night_shift',
        'overtime_allowed_after_minutes',
        'planned_hours',
        'overtime_start_minutes',
        'night_rules',
        'overtime_rules',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'workdays' => 'array',
            'is_night_shift' => 'boolean',
            'planned_hours' => 'decimal:2',
            'night_rules' => 'array',
            'overtime_rules' => 'array',
        ];
    }

    /**
     * True when the shift's end_time is earlier than its start_time —
     * the schema-level representation of an overnight shift (see the
     * migration's docblock).
     */
    public function crossesMidnight(): bool
    {
        return $this->end_time < $this->start_time;
    }
}
