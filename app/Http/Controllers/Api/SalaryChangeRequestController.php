<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Lifecycle\CreateSalaryChangeRequestAction;
use App\Application\Actions\Lifecycle\ExecuteSalaryChangeRequestAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\LifecyclePayrollImpact;
use App\Domain\Lifecycle\Models\SalaryChange;
use App\Domain\Lifecycle\Models\SalaryChangeRequest;
use App\Http\Controllers\Api\Concerns\TransitionsLifecycleRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\DecideLifecycleRequest;
use App\Http\Requests\Lifecycle\RejectLifecycleRequest;
use App\Http\Requests\Lifecycle\StoreSalaryChangeRequestRequest;
use App\Http\Resources\LifecyclePayrollImpactResource;
use App\Http\Resources\SalaryChangeRequestResource;
use App\Http\Resources\SalaryChangeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class SalaryChangeRequestController extends Controller
{
    use TransitionsLifecycleRequests;

    public function index(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', [SalaryChangeRequest::class, $company]);

        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $visibleEmployeeIds = $access->employeeIdsForAnyGrantedPermissions(
            $actor,
            (int) $company->id,
            ['salary_changes.view', 'salary_changes.manage'],
        );

        $query = SalaryChangeRequest::forCompany($company->id)->with('changes.employee:id,employee_number,first_name,last_name');
        $query->whereDoesntHave('changes', fn ($changes) => $changes->whereNotIn('employee_id', $visibleEmployeeIds));

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return SalaryChangeRequestResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $id): JsonResponse
    {
        $model = SalaryChangeRequest::forCompany($company->id)->with('changes.employee:id,employee_number,first_name,last_name')->findOrFail($id);
        $this->authorize('view', $model);

        return $this->withImpacts($model);
    }

    public function store(
        StoreSalaryChangeRequestRequest $request,
        Company $company,
        CreateSalaryChangeRequestAction $action,
        ReportAccess $access,
    ): JsonResponse
    {
        $this->authorize('create', [SalaryChangeRequest::class, $company]);

        $actor = $request->user();
        if (! $actor instanceof User || ! $this->canManageTargets($actor, (int) $company->id, $request->validated(), $access)) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        try {
            $model = $action->execute($company->id, $request->validated(), $request->user()->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new SalaryChangeRequestResource($model))->response()->setStatusCode(201);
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

    public function execute(Request $request, Company $company, int $id, ExecuteSalaryChangeRequestAction $action): JsonResponse
    {
        $model = SalaryChangeRequest::forCompany($company->id)->findOrFail($id);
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
        $model = SalaryChangeRequest::forCompany($company->id)->findOrFail($id);
        $result = $this->transitionRequest($request, $model, $ability, $target, $reason);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return (new SalaryChangeRequestResource($result->load('changes')))->response();
    }

    /** Executed per-employee salary history (old/new/effective date/source request). */
    public function history(Request $request, Company $company, int $employee, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', [SalaryChangeRequest::class, $company]);

        $subject = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($employee);
        $actor = $request->user();
        if (! $actor instanceof User || ! $access->canSeeEmployeeWithinAnyGrantedPermission(
            $actor,
            (int) $company->id,
            ['salary_changes.view', 'salary_changes.manage'],
            (int) $subject->id,
        )) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $rows = SalaryChange::forCompany($company->id)
            ->where('employee_id', $subject->id)
            ->where('status', SalaryChange::STATUS_EXECUTED)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25));

        return SalaryChangeResource::collection($rows)->response();
    }

    /**
     * Restrict a proposed salary operation to employees within the creator's
     * current salary-management scope before creating any request rows.
     *
     * @param  array<string, mixed>  $data
     */
    private function canManageTargets(User $actor, int $companyId, array $data, ReportAccess $access): bool
    {
        $targets = DB::table('employees')->where('company_id', $companyId);
        $scope = $data['target_scope'] ?? 'employees';

        if ($scope === 'employees') {
            $ids = collect($data['employees'] ?? [])->pluck('employee_id')->all();
            $targets->whereIn('id', $ids);
        } else {
            $targets->where('status', 'active')
                ->whereNotNull('current_salary')
                ->where('current_salary', '>', 0);

            if ($scope === 'department') {
                $targets->where('department_id', $data['department_id'] ?? 0);
            }
        }

        if (! $targets->exists()) {
            return true;
        }

        return $access->scopeCoversEmployeeIds(
            $actor,
            $companyId,
            'salary_changes.manage',
            $targets->select('id as employee_id'),
            'employee_id',
        );
    }

    private function withImpacts(SalaryChangeRequest $model): JsonResponse
    {
        $model->loadMissing('changes.employee:id,employee_number,first_name,last_name');

        $impacts = LifecyclePayrollImpact::forCompany($model->company_id)
            ->where('source_type', LifecyclePayrollImpact::SOURCE_SALARY_CHANGE)
            ->whereIn('source_id', $model->changes->pluck('id'))
            ->orderBy('id')
            ->get();

        return (new SalaryChangeRequestResource($model))
            ->additional(['payroll_impacts' => LifecyclePayrollImpactResource::collection($impacts)->resolve()])
            ->response();
    }
}
