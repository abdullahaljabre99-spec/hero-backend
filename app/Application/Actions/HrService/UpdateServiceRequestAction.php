<?php

namespace App\Application\Actions\HrService;

use App\Domain\HrService\Enums\AttachmentPolicy;
use App\Domain\HrService\Exceptions\HrServiceException;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\HrService\Models\ServiceRequestEvent;
use App\Domain\HrService\Services\ServiceRequestDataValidator;
use Illuminate\Support\Facades\DB;

/** Edits the data of a draft or returned request (never one that is under review or decided). */
class UpdateServiceRequestAction
{
    public function __construct(private readonly ServiceRequestDataValidator $validator) {}

    /**
     * @param  array<string, mixed>|null  $data  null = leave data unchanged
     *
     * @throws HrServiceException
     */
    public function execute(ServiceRequest $request, ?array $data, bool $attachmentProvided, ?string $attachmentReference, int $actorUserId): ServiceRequest
    {
        return DB::transaction(function () use ($request, $data, $attachmentProvided, $attachmentReference, $actorUserId) {
            $locked = ServiceRequest::withoutGlobalScopes()
                ->where('company_id', $request->company_id)
                ->lockForUpdate()
                ->findOrFail($request->id);

            if (! $locked->status->isEditableByRequester()) {
                throw HrServiceException::notEditable($locked->status->value);
            }

            if ($data !== null) {
                $locked->submitted_data = $this->validator->validate($locked->fields_snapshot ?? [], $data, enforceRequired: false);
            }

            if ($attachmentProvided) {
                if ($attachmentReference !== null && $locked->attachment_policy === AttachmentPolicy::None) {
                    throw HrServiceException::attachmentNotAllowed();
                }
                $locked->attachment_reference = $attachmentReference;
            }

            $locked->save();

            ServiceRequestEvent::create([
                'company_id' => $locked->company_id,
                'service_request_id' => $locked->id,
                'event_type' => 'edited',
                'from_status' => $locked->status->value,
                'to_status' => $locked->status->value,
                'actor_user_id' => $actorUserId,
            ]);

            return $locked->fresh();
        });
    }
}
