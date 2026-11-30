<?php

namespace App\Domain\Attendance\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use App\Domain\Organization\Models\Branch;
use Database\Factories\AttendanceDeviceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AttendanceDevice extends Model
{
    use BelongsToCompany;

    /** @use HasFactory<AttendanceDeviceFactory> */
    use HasFactory, SoftDeletes;

    protected static function newFactory()
    {
        return AttendanceDeviceFactory::new();
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'code',
        'location',
        'device_type',
        'verification_method',
        'status',
        'added_at',
        'notes',
        'integration_config',
    ];

    protected function casts(): array
    {
        return [
            'added_at' => 'datetime',
            'integration_config' => 'array',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
