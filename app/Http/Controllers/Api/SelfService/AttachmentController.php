<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Services\Attachment\RequestAttachmentService;
use App\Domain\Attachment\Models\RequestAttachment;
use App\Http\Controllers\Api\RequestAttachmentController;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attachment\UploadAttachmentRequest;
use App\Http\Resources\RequestAttachmentResource;

/** Self-service upload/download: company and employee come from the authenticated user, never the client. */
class AttachmentController extends Controller
{
    use ResolvesSelfService;

    public function store(UploadAttachmentRequest $request, RequestAttachmentService $attachments)
    {
        $attachment = $attachments->upload($request->file('file'), $this->ctx()->companyId, $request->user(), $this->ctx()->employee->id);

        return RequestAttachmentResource::make($attachment)->response()->setStatusCode(201);
    }

    public function download(RequestAttachment $attachment)
    {
        $ctx = $this->ctx();
        $own = (int) $attachment->company_id === (int) $ctx->companyId
            && ((int) $attachment->uploaded_by_user_id === (int) $ctx->userId
                || ($attachment->isAttached() && (int) $attachment->owner_employee_id === (int) $ctx->employee->id));
        abort_unless($own, 404);

        return RequestAttachmentController::streamFile($attachment);
    }
}
