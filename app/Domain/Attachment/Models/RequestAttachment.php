<?php

namespace App\Domain\Attachment\Models;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An uploaded HR document. `storage_key` and `disk` are internal and hidden from every API payload.
 *
 * @property int $id
 * @property string $uuid
 * @property int $company_id
 * @property int $uploaded_by_user_id
 * @property int|null $owner_employee_id
 * @property string|null $attachable_type
 * @property int|null $attachable_id
 * @property string $disk
 * @property string $storage_key
 * @property string $original_name
 * @property string $mime_type
 * @property int $size_bytes
 */
class RequestAttachment extends Model
{
    protected $fillable = [
        'uuid', 'company_id', 'uploaded_by_user_id', 'owner_employee_id', 'attachable_type', 'attachable_id',
        'attached_at', 'disk', 'storage_key', 'original_name', 'mime_type', 'size_bytes', 'sha256',
    ];

    protected $hidden = ['disk', 'storage_key', 'sha256'];

    protected function casts(): array
    {
        return ['attached_at' => 'datetime'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    public function isAttached(): bool
    {
        return $this->attachable_type !== null && $this->attachable_id !== null;
    }
}
