<?php

namespace App\Domain\Notification\Models;

use App\Domain\Company\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Announcement extends Model
{
    use BelongsToCompany;

    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_SELECTED = 'selected';

    protected $fillable = [
        'company_id', 'title', 'body', 'audience_type', 'recipient_count', 'created_by_user_id', 'published_at',
    ];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'recipient_count' => 'integer'];
    }

    protected static function booted(): void
    {
        // A published announcement and its audience are an audit record.
        static::updating(fn () => throw new LogicException('Announcements are immutable once published.'));
        static::deleting(fn () => throw new LogicException('Announcements are never deleted.'));
    }

    public function scopeForCompany(Builder $builder, int $companyId): Builder
    {
        return $builder->where($this->getTable().'.company_id', $companyId);
    }

    public function audiences(): HasMany
    {
        return $this->hasMany(AnnouncementAudience::class);
    }
}
