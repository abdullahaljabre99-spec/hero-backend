<?php

namespace App\Domain\Notification\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class AnnouncementAudience extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'announcement_id', 'branch_id', 'department_id', 'section_id', 'employee_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Announcement audiences are immutable.'));
        static::deleting(fn () => throw new LogicException('Announcement audiences are never deleted.'));
    }
}
