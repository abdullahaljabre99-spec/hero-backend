<?php

namespace App\Domain\Attendance\Printing\Models;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Organization\Models\Branch;
use Database\Factories\AttendancePrinterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AttendancePrinter extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<AttendancePrinterFactory> */
    use HasFactory, SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected static function newFactory()
    {
        return AttendancePrinterFactory::new();
    }

    protected $fillable = [
        'company_id', 'branch_id', 'device_id', 'name', 'code', 'driver',
        'connection', 'status', 'is_default', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'connection' => 'array',
            'is_default' => 'boolean',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->deleted_at === null;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'device_id');
    }
}
