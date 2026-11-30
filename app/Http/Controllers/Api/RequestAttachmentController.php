<?php

namespace App\Http\Controllers\Api;

use App\Application\Services\Attachment\RequestAttachmentService;
use App\Domain\Attachment\Models\RequestAttachment;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attachment\UploadAttachmentRequest;
use App\Http\Resources\RequestAttachmentResource;
use Illuminate\Support\Facades\Storage;

/**
 * Upload / download of HR request documents (F-11). Files live on a private disk; responses never
 * contain a path or URL, and every download is authorized against tenant + resource permissions.
 */
class RequestAttachmentController extends Controller
{
    public function store(UploadAttachmentRequest $request, Company $company, RequestAttachmentService $attachments)
    {
        $this->authorize('create', RequestAttachment::class);

        $ownerEmployeeId = $request->input('employee_id');
        if ($ownerEmployeeId !== null && ! Employee::query()->where('company_id', $company->id)->whereKey($ownerEmployeeId)->exists()) {
            abort(422, 'The employee does not belong to this company.');
        }

        $attachment = $attachments->upload($request->file('file'), $company->id, $request->user(), $ownerEmployeeId ? (int) $ownerEmployeeId : null);

        return RequestAttachmentResource::make($attachment)->response()->setStatusCode(201);
    }

    public function download(Company $company, RequestAttachment $attachment)
    {
        $this->authorize('view', $attachment);

        return $this->stream($attachment);
    }

    public static function streamFile(RequestAttachment $attachment)
    {
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->storage_key), 404);

        $ext = pathinfo($attachment->storage_key, PATHINFO_EXTENSION);
        $name = 'attachment-'.$attachment->uuid.'.'.$ext;

        return Storage::disk($attachment->disk)->download($attachment->storage_key, $name, [
            'Content-Type' => $attachment->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function stream(RequestAttachment $attachment)
    {
        return self::streamFile($attachment);
    }
}
