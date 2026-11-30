<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Lifecycle\CreateTransferRequestAction;
use App\Application\Actions\Lifecycle\ExecuteTransferRequestAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\TransferRequest;
use App\Http\Controllers\Api\Concerns\TransitionsLifecycleRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\DecideLifecycleRequest;
use App\Http\Requests\Lifecycle\RejectLifecycleRequest;
use App\Http\Requests\Lifecycle\StoreTransferRequestRequest;
use App\Http\Resources\TransferRequestResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Auth\Access\AuthorizationException;

class TransferRequestController extends Controller
{
    use TransitionsLifecycleRequests;

    public function index(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', [TransferRequest::class, $company]);

        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $query = TransferRequest::forCompany($company->id)
            ->with('employee:id,employee_number,first_name,last_name')
            ->whereIn(
            'employee_id',
            $access->employeeIdsForAnyGrantedPermissions(
                $actor,
                $company->id,
                ['transfers.view', 'transfers.manage'],
            ),
        );

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        return TransferRequestResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $id): JsonResponse
    {
        $model = TransferRequest::forCompany($company->id)->findOrFail($id);
        $this->authorize('view', $model);

        return (new TransferRequestResource($model))->response();
    }

    public function store(StoreTransferRequestRequest $request, Company $company, CreateTransferRequestAction $action, ReportAccess $access): JsonResponse
    {
        $this->authorize('create', [TransferRequest::class, $company]);

        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($request->validated('employee_id'));
        if (! $access->canSeeEmployeeWithinAnyGrantedPermission(
            $actor,
            $company->id,
            ['transfers.manage'],
            (int) $employee->id,
        )) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        try {
            $model = $action->execute($employee, $request->validated(), $actor->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new TransferRequestResource($model))->response()->setStatusCode(201);
    }

    public function submit(Request $request, Company $company, int $id): JsonResponse
    {
        return $this->respond($request, $company, $id, 'update', LifecycleRequestStatus::Submitted);
    }

    public function approve(DecideLifecycleRequest $request, Company $company, int $id): JsonResponse
    {
        return $this->respond($request, $company, $id, 'approve', LifecycleRequestStatus::Approved, $request->validated('reason'));
    }

    public function reject(RejectLifecycleRequest $request, Company $company, int $id): JsonResponse
    {
        return $this->respond($request, $company, $id, 'approve', LifecycleRequestStatus::Rejected, $request->validated('reason'));
    }

    public function cancel(Request $request, Company $company, int $id): JsonResponse
    {
        return $this->respond($request, $company, $id, 'update', LifecycleRequestStatus::Cancelled);
    }

    public function execute(Request $request, Company $company, int $id, ExecuteTransferRequestAction $action): JsonResponse
    {
        $model = TransferRequest::forCompany($company->id)->findOrFail($id);
        $this->authorize('execute', $model);

        try {
            $model = $action->execute($model, $request->user()->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new TransferRequestResource($model))->response();
    }

    private function respond(Request $request, Company $company, int $id, string $ability, LifecycleRequestStatus $target, ?string $reason = null): JsonResponse
    {
        $model = TransferRequest::forCompany($company->id)->findOrFail($id);
        $result = $this->transitionRequest($request, $model, $ability, $target, $reason);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return (new TransferRequestResource($result))->response();
    }
}
