<?php

namespace App\Domain\Notification\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class UserNotification extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $fillable = [
        'company_id', 'recipient_user_id', 'event_type', 'title', 'body',
        'source_type', 'source_id', 'dedupe_key', 'read_at',
    ];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where($this->getTable().'.company_id', $companyId);
    }

    public function scopeForRecipient(Builder $builder, int $userId): Builder
    {
        return $builder->where($this->getTable().'.recipient_user_id', $userId);
    }

    public function scopeUnread(Builder $builder): Builder
    {
        return $builder->whereNull($this->getTable().'.read_at');
    }
}
