<?php

namespace App\Application\Services\Attachment;

use App\Domain\Attachment\Models\RequestAttachment;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The only place that writes, verifies and claims HR attachments (F-11).
 *
 *  - upload(): content-type is sniffed from the bytes (finfo) and must be in the allow-list; size is
 *    capped; the stored key is generated here (`{company}/{uuid}.{ext}`) and never contains
 *    anything from the client; the file goes to the private disk.
 *  - claimable(): a request may only consume an attachment that (a) exists, (b) belongs to the same
 *    company, (c) was uploaded by the acting user, and (d) is not attached to anything yet.
 *  - claim(): binds the attachment to the request record (locked update, so two requests cannot claim
 *    the same file).
 */
class RequestAttachmentService
{
    public function upload(UploadedFile $file, int $companyId, User $actor, ?int $ownerEmployeeId = null): RequestAttachment
    {
        $allowed = (array) config('attachments.allowed_mimes');
        $realMime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';

        if (! array_key_exists($realMime, $allowed)) {
            throw ValidationException::withMessages(['file' => 'Unsupported file content type. Allowed: '.implode(', ', array_values($allowed)).'.']);
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > (int) config('attachments.max_kb') * 1024) {
            throw ValidationException::withMessages(['file' => 'The file size is outside the allowed range.']);
        }

        $uuid = (string) Str::uuid();
        $key = $companyId.'/'.$uuid.'.'.$allowed[$realMime];
        $disk = (string) config('attachments.disk');

        $stream = fopen($file->getRealPath(), 'rb');
        try {
            Storage::disk($disk)->put($key, $stream, ['visibility' => 'private']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return RequestAttachment::create([
            'uuid' => $uuid,
            'company_id' => $companyId,
            'uploaded_by_user_id' => $actor->id,
            'owner_employee_id' => $ownerEmployeeId,
            'disk' => $disk,
            'storage_key' => $key,
            'original_name' => Str::limit(preg_replace('/[^\p{L}\p{N}._ -]/u', '_', $file->getClientOriginalName()) ?: 'file', 200, ''),
            'mime_type' => $realMime,
            'size_bytes' => $size,
            'sha256' => hash_file('sha256', $file->getRealPath()),
        ]);
    }

    /** The unattached upload this actor may attach to a request of $companyId, or null. */
    public function claimable(?int $attachmentId, User $actor, int $companyId): ?RequestAttachment
    {
        if ($attachmentId === null) {
            return null;
        }

        $attachment = RequestAttachment::query()
            ->where('company_id', $companyId)
            ->where('uploaded_by_user_id', $actor->id)
            ->whereNull('attachable_type')
            ->find($attachmentId);

        return $attachment !== null && Storage::disk($attachment->disk)->exists($attachment->storage_key) ? $attachment : null;
    }

    /** Verified-attachment check for a record (used by "attachment required" rules). */
    public function hasVerifiedAttachment(Model $record): bool
    {
        return RequestAttachment::query()
            ->where('company_id', $record->getAttribute('company_id'))
            ->where('attachable_type', $record->getMorphClass())
            ->where('attachable_id', $record->getKey())
            ->exists();
    }

    public function claim(RequestAttachment $attachment, Model $record): RequestAttachment
    {
        return DB::transaction(function () use ($attachment, $record) {
            $locked = RequestAttachment::query()->lockForUpdate()->findOrFail($attachment->id);

            if ($locked->isAttached() || (int) $locked->company_id !== (int) $record->getAttribute('company_id')) {
                throw new RuntimeException('This attachment cannot be attached to the request.');
            }

            $locked->forceFill([
                'attachable_type' => $record->getMorphClass(),
                'attachable_id' => $record->getKey(),
                'attached_at' => now(),
                'owner_employee_id' => $locked->owner_employee_id ?? $record->getAttribute('employee_id'),
            ])->save();

            return $locked;
        });
    }
}
