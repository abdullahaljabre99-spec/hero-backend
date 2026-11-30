<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Actions\HrService\SaveServiceCatalogItemAction;
use App\Application\Actions\HrService\ServiceRequestWorkflowCoordinator;
use App\Application\Actions\HrService\TransitionServiceRequestAction;
use App\Domain\Company\Models\Company;
use App\Domain\HrService\Exceptions\HrServiceException;
use App\Domain\HrService\Models\ServiceCatalogItem;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowDefinitionException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\NoMatchingConditionSetException;
use App\Domain\Workflow\Exceptions\UnauthorizedApproverException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\SaveServiceCatalogItemRequest;
use App\Http\Resources\ServiceCatalogItemResource;
use App\Http\Resources\ServiceRequestResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Company-level administration of the catalog and the HR work queue. */
class HrServiceAdminController extends Controller
{
    use ResolvesSelfService;

    public function catalogIndex(Company $company): JsonResponse
    {
        $this->authorize('viewAny', [ServiceCatalogItem::class, $company]);

        return ServiceCatalogItemResource::collection(
            ServiceCatalogItem::forCompany($company->id)->orderBy('name')->paginate($this->perPage())
        )->response();
    }

    public function catalogStore(SaveServiceCatalogItemRequest $request, Company $company, SaveServiceCatalogItemAction $action): JsonResponse
    {
        $this->authorize('create', [ServiceCatalogItem::class, $company]);

        $item = $action->create($company->id, $request->validated(), $request->user()->id);

        return (new ServiceCatalogItemResource($item))->response()->setStatusCode(201);
    }

    public function catalogUpdate(SaveServiceCatalogItemRequest $request, Company $company, int $item, SaveServiceCatalogItemAction $action): JsonResponse
    {
        $model = ServiceCatalogItem::forCompany($company->id)->findOrFail($item);
        $this->authorize('update', $model);

        return (new ServiceCatalogItemResource($action->update($model, $request->validated())))->response();
    }

    public function requestIndex(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', [ServiceRequest::class, $company]);

        $rows = ServiceRequest::forCompany($company->id)
            ->with('workflowInstance.steps')
            ->where('status', '!=', 'draft') // a draft is private to its owner until submitted
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->orderByDesc('id')->paginate($this->perPage());

        return ServiceRequestResource::collection($rows)->response();
    }

    public function requestShow(Company $company, int $serviceRequest): JsonResponse
    {
        $model = $this->find($company, $serviceRequest);
        $this->authorize('view', $model);

        return (new ServiceRequestResource($model->load(['events', 'workflowInstance.steps'])))->response();
    }

    public function startReview(Company $company, int $serviceRequest, ServiceRequestWorkflowCoordinator $coordinator): JsonResponse
    {
        $model = $this->find($company, $serviceRequest);
        $this->authorize('review', $model);

        return $this->run(fn () => $coordinator->startReview($model, request()->user()));
    }

    public function approve(Request $request, Company $company, int $serviceRequest, ServiceRequestWorkflowCoordinator $coordinator): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
            'expected_step_order' => ['sometimes', 'integer', 'min:1'],
        ]);
        $model = $this->find($company, $serviceRequest);
        $this->authorize('decide', $model);

        return $this->run(fn () => $coordinator->approve($model, $request->user(), $data['reason'] ?? null, $data['expected_step_order'] ?? null));
    }

    public function reject(Request $request, Company $company, int $serviceRequest, ServiceRequestWorkflowCoordinator $coordinator): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'expected_step_order' => ['sometimes', 'integer', 'min:1'],
        ]);
        $model = $this->find($company, $serviceRequest);
        $this->authorize('decide', $model);

        return $this->run(fn () => $coordinator->reject($model, $request->user(), $data['reason'], $data['expected_step_order'] ?? null));
    }

    public function returnForChanges(Request $request, Company $company, int $serviceRequest, ServiceRequestWorkflowCoordinator $coordinator): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
            'expected_step_order' => ['sometimes', 'integer', 'min:1'],
        ]);
        $model = $this->find($company, $serviceRequest);
        $this->authorize('decide', $model);

        return $this->run(fn () => $coordinator->returnForChanges($model, $request->user(), $data['reason'], $data['expected_step_order'] ?? null));
    }

    public function complete(Request $request, Company $company, int $serviceRequest, TransitionServiceRequestAction $action): JsonResponse
    {
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:2000']]);
        $model = $this->find($company, $serviceRequest);
        $this->authorize('complete', $model);

        return $this->run(fn () => $action->complete($model, $request->user()->id, $data['notes'] ?? null));
    }

    private function find(Company $company, int $id): ServiceRequest
    {
        $model = ServiceRequest::forCompany($company->id)->findOrFail($id);
        abort_if($model->status->value === 'draft', 404); // drafts are not visible to the work queue

        return $model;
    }

    private function run(\Closure $fn): JsonResponse
    {
        try {
            return (new ServiceRequestResource($fn()))->response();
        } catch (HrServiceException $e) {
            return $this->hrServiceError($e);
        } catch (UnauthorizedApproverException $e) {
            abort(403, $e->getMessage());
        } catch (ApproverNotResolvedException $e) {
            abort(422, $e->getMessage());
        } catch (WorkflowStepMismatchException|InvalidWorkflowTransitionException $e) {
            abort(409, $e->getMessage());
        } catch (InvalidWorkflowDefinitionException|NoMatchingConditionSetException $e) {
            abort(422, $e->getMessage());
        }
    }
}
