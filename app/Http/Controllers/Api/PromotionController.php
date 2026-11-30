<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Lifecycle\CreatePromotionAction;
use App\Application\Actions\Lifecycle\ExecutePromotionAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\LifecyclePayrollImpact;
use App\Domain\Lifecycle\Models\Promotion;
use App\Http\Controllers\Api\Concerns\TransitionsLifecycleRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\DecideLifecycleRequest;
use App\Http\Requests\Lifecycle\RejectLifecycleRequest;
use App\Http\Requests\Lifecycle\StorePromotionRequest;
use App\Http\Resources\LifecyclePayrollImpactResource;
use App\Http\Resources\PromotionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Auth\Access\AuthorizationException;

class PromotionController extends Controller
{
    use TransitionsLifecycleRequests;

    public function index(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', [Promotion::class, $company]);

        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $query = Promotion::forCompany($company->id)
            ->with('employee:id,employee_number,first_name,last_name')
            ->whereIn(
            'employee_id',
            $access->employeeIdsForAnyGrantedPermissions(
                $actor,
                $company->id,
                ['promotions.view', 'promotions.manage'],
            ),
        );

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        return PromotionResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $id): JsonResponse
    {
        $model = Promotion::forCompany($company->id)->findOrFail($id);
        $this->authorize('view', $model);

        return $this->withImpacts($model);
    }

    public function store(StorePromotionRequest $request, Company $company, CreatePromotionAction $action, ReportAccess $access): JsonResponse
    {
        $this->authorize('create', [Promotion::class, $company]);

        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($request->validated('employee_id'));
        if (! $access->canSeeEmployeeWithinAnyGrantedPermission(
            $actor,
            $company->id,
            ['promotions.manage'],
            (int) $employee->id,
        )) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        try {
            $model = $action->execute($employee, $request->validated(), $actor->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new PromotionResource($model))->response()->setStatusCode(201);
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

    public function execute(Request $request, Company $company, int $id, ExecutePromotionAction $action): JsonResponse
    {
        $model = Promotion::forCompany($company->id)->findOrFail($id);
        $this->authorize('execute', $model);

        try {
            $model = $action->execute($model, $request->user()->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return $this->withImpacts($model);
    }

    private function respond(Request $request, Company $company, int $id, string $ability, LifecycleRequestStatus $target, ?string $reason = null): JsonResponse
    {
        $model = Promotion::forCompany($company->id)->findOrFail($id);
        $result = $this->transitionRequest($request, $model, $ability, $target, $reason);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return (new PromotionResource($result))->response();
    }

    private function withImpacts(Promotion $model): JsonResponse
    {
        $impacts = LifecyclePayrollImpact::forCompany($model->company_id)
            ->where('source_type', LifecyclePayrollImpact::SOURCE_PROMOTION)
            ->where('source_id', $model->id)
            ->orderBy('id')
            ->get();

        return (new PromotionResource($model))
            ->additional(['payroll_impacts' => LifecyclePayrollImpactResource::collection($impacts)->resolve()])
            ->response();
    }
}
