<?php

namespace App\Application\Actions\HrService;

use App\Domain\Employee\Models\Employee;
use App\Domain\HrService\Enums\AttachmentPolicy;
use App\Domain\HrService\Enums\ServiceRequestStatus;
use App\Domain\HrService\Exceptions\HrServiceException;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\HrService\Models\ServiceRequestEvent;
use App\Domain\HrService\Services\ServiceRequestDataValidator;
use Illuminate\Support\Facades\DB;

/**
 * Saves a draft service request for an employee ("Save != Submit"). The catalog
 * definition is snapshotted so a later catalog edit never rewrites the request.
 */
class CreateServiceRequestAction
{
    public function __construct(private readonly ServiceRequestDataValidator $validator) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws HrServiceException
     */
    public function execute(Employee $employee, ServiceCatalogItem $item, array $data, ?string $attachmentReference, int $actorUserId): ServiceRequest
    {
        if ((int) $item->company_id !== (int) $employee->company_id) {
            // Defensive: callers resolve the item inside the employee's company already.
            throw HrServiceException::inactiveItem();
        }

        if (! $item->is_active) {
            throw HrServiceException::inactiveItem();
        }

        if ($attachmentReference !== null && $item->attachment_policy === AttachmentPolicy::None) {
            throw HrServiceException::attachmentNotAllowed();
        }

        $schema = $item->fields_schema ?? [];
        $clean = $this->validator->validate($schema, $data, enforceRequired: false);

        return DB::transaction(function () use ($employee, $item, $schema, $clean, $attachmentReference, $actorUserId) {
            $request = ServiceRequest::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'service_catalog_item_id' => $item->id,
                'status' => ServiceRequestStatus::Draft,
                'submitted_data' => $clean,
                'service_name' => $item->name,
                'fields_snapshot' => $schema,
                'attachment_policy' => $item->attachment_policy,
                'sla_hours' => $item->sla_hours,
                'attachment_reference' => $attachmentReference,
                'created_by_user_id' => $actorUserId,
            ]);

            ServiceRequestEvent::create([
                'company_id' => $request->company_id,
                'service_request_id' => $request->id,
                'event_type' => 'created',
                'to_status' => ServiceRequestStatus::Draft->value,
                'actor_user_id' => $actorUserId,
            ]);

            return $request->fresh();
        });
    }
}
