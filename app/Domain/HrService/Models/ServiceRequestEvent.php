<?php

namespace App\Domain\HrService\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class ServiceRequestEvent extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'service_request_id', 'event_type', 'from_status', 'to_status', 'actor_user_id', 'notes'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Service request history is append-only.'));
        static::deleting(fn () => throw new LogicException('Service request history is append-only.'));
    }
}
