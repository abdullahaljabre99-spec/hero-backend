<?php

namespace App\Domain\Shift\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Database\Factories\WorkScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkSchedule extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<WorkScheduleFactory> */
    use HasFactory, SoftDeletes;

    public const TYPE_FIXED = 'fixed';

    public const TYPE_VARIABLE = 'variable';

    public const TYPE_WEEKLY = 'weekly';

    public const TYPE_MONTHLY = 'monthly';

    public const TYPE_SHIFT = 'shift';

    public const TYPE_NO_PUNCH = 'no_punch';

    protected static function newFactory()
    {
        return WorkScheduleFactory::new();
    }

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'schedule_type',
        'shift_id',
        'config',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
