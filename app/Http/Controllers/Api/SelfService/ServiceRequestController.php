<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Actions\HrService\CreateServiceRequestAction;
use App\Application\Actions\HrService\ServiceRequestWorkflowCoordinator;
use App\Application\Actions\HrService\UpdateServiceRequestAction;
use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Application\Services\Attachment\RequestAttachmentService;
use App\Domain\HrService\Exceptions\HrServiceException;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowDefinitionException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\NoMatchingConditionSetException;
use App\Domain\Workflow\Exceptions\UnauthorizedCancellationException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\StoreOwnServiceRequest;
use App\Http\Requests\SelfService\UpdateOwnServiceRequest;
use App\Http\Resources\ServiceCatalogItemResource;
use App\Http\Resources\ServiceRequestResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceRequestController extends Controller
{
    use ResolvesSelfService;

    public function catalog(): JsonResponse
    {
        $items = ServiceCatalogItem::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->where('is_active', true)->orderBy('name')->get();

        return ServiceCatalogItemResource::collection($items)->response();
    }

    public function index(Request $request, OwnRecordQuery $own): JsonResponse
    {
        $rows = $own->for(ServiceRequest::class, $this->ctx())
            ->with('workflowInstance.steps')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('id')->paginate($this->perPage());

        return ServiceRequestResource::collection($rows)->response();
    }

    public function show(int $serviceRequest, OwnRecordQuery $own): JsonResponse
    {
        return (new ServiceRequestResource($own->for(ServiceRequest::class, $this->ctx())->with(['events', 'workflowInstance.steps'])->findOrFail($serviceRequest)))->response();
    }

    public function store(StoreOwnServiceRequest $request, CreateServiceRequestAction $action): JsonResponse
    {
        $d = $request->validated();
        $item = ServiceCatalogItem::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)->findOrFail($d['service_catalog_item_id']);

        $attachments = app(RequestAttachmentService::class);
        $attachment = $attachments->claimable($d['attachment_id'] ?? null, $request->user(), $this->ctx()->companyId);
        if (($d['attachment_id'] ?? null) !== null && $attachment === null) {
            return response()->json(['error' => 'invalid_attachment', 'message' => 'The attachment is not a valid upload of yours; upload the document first.'], 422);
        }

        try {
            // `attachment_reference` keeps only the verified upload's uuid; the binding itself is the
            // request_attachments row claimed below.
            $created = $action->execute($this->ctx()->employee, $item, $d['data'] ?? [], $attachment?->uuid, $this->ctx()->userId);
        } catch (HrServiceException $e) {
            return $this->hrServiceError($e);
        } catch (UnauthorizedCancellationException $e) {
            abort(403, $e->getMessage());
        } catch (WorkflowStepMismatchException|InvalidWorkflowTransitionException $e) {
            abort(409, $e->getMessage());
        } catch (ApproverNotResolvedException|InvalidWorkflowDefinitionException|NoMatchingConditionSetException $e) {
            abort(422, $e->getMessage());
        }

        if ($attachment !== null) {
            $attachments->claim($attachment, $created);
        }

        return (new ServiceRequestResource($created))->response()->setStatusCode(201);
    }

    public function update(UpdateOwnServiceRequest $request, int $serviceRequest, OwnRecordQuery $own, UpdateServiceRequestAction $action): JsonResponse
    {
        $model = $own->for(ServiceRequest::class, $this->ctx())->findOrFail($serviceRequest);
        $d = $request->validated();

        $attachments = app(RequestAttachmentService::class);
        $attachment = $attachments->claimable($d['attachment_id'] ?? null, $request->user(), $this->ctx()->companyId);
        if (($d['attachment_id'] ?? null) !== null && $attachment === null) {
            return response()->json(['error' => 'invalid_attachment', 'message' => 'The attachment is not a valid upload of yours; upload the document first.'], 422);
        }

        try {
            $updated = $action->execute($model, $d['data'] ?? null, array_key_exists('attachment_id', $d), $attachment?->uuid, $this->ctx()->userId);
        } catch (HrServiceException $e) {
            return $this->hrServiceError($e);
        }

        if ($attachment !== null) {
            $attachments->claim($attachment, $updated);
        }

        return (new ServiceRequestResource($updated))->response();
    }

    public function submit(int $serviceRequest, OwnRecordQuery $own, ServiceRequestWorkflowCoordinator $coordinator): JsonResponse
    {
        $model = $own->for(ServiceRequest::class, $this->ctx())->findOrFail($serviceRequest);

        try {
            return (new ServiceRequestResource($coordinator->submit($model, request()->user())))->response();
        } catch (HrServiceException $e) {
            return $this->hrServiceError($e);
        } catch (UnauthorizedCancellationException $e) {
            abort(403, $e->getMessage());
        } catch (WorkflowStepMismatchException|InvalidWorkflowTransitionException $e) {
            abort(409, $e->getMessage());
        } catch (ApproverNotResolvedException|InvalidWorkflowDefinitionException|NoMatchingConditionSetException $e) {
            abort(422, $e->getMessage());
        }
    }

    public function cancel(Request $request, int $serviceRequest, OwnRecordQuery $own, ServiceRequestWorkflowCoordinator $coordinator): JsonResponse
    {
        $request->validate(['cancellation_reason' => ['nullable', 'string', 'max:2000']]);
        $model = $own->for(ServiceRequest::class, $this->ctx())->findOrFail($serviceRequest);

        try {
            return (new ServiceRequestResource($coordinator->cancel($model, $request->user(), $request->input('cancellation_reason'))))->response();
        } catch (HrServiceException $e) {
            return $this->hrServiceError($e);
        } catch (UnauthorizedCancellationException $e) {
            abort(403, $e->getMessage());
        } catch (WorkflowStepMismatchException|InvalidWorkflowTransitionException $e) {
            abort(409, $e->getMessage());
        }
    }
}
