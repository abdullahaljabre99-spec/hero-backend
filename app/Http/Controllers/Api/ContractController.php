<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Lifecycle\CreateContractAction;
use App\Application\Actions\Lifecycle\ExpireContractAction;
use App\Application\Actions\Lifecycle\ExpireDueContractsAction;
use App\Application\Actions\Lifecycle\ReplaceContractAction;
use App\Application\Actions\Lifecycle\UpdateContractAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Services\LifecycleSettingService;
use App\Http\Controllers\Api\Concerns\RendersLifecycleErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\ReplaceContractRequest;
use App\Http\Requests\Lifecycle\StoreContractRequest;
use App\Http\Requests\Lifecycle\UpdateContractRequest;
use App\Http\Resources\ContractResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContractController extends Controller
{
    use RendersLifecycleErrors;

    public function index(
        Request $request,
        Company $company,
        LifecycleSettingService $settings,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('viewAny', [Contract::class, $company]);

        $query = Contract::forCompany($company->id)->whereIn(
            'employee_id',
            $reportAccess->employeeIdsForAnyGrantedPermissions(
                $request->user(),
                $company->id,
                ['contracts.view', 'contracts.manage'],
            ),
        );

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Expiry-aware listing: active contracts ending within the window.
        // With no explicit window and no configured company default, the
        // expiring view is empty rather than guessing a period.
        if ($request->boolean('expiring') || $request->filled('expiring_within_days')) {
            $window = $settings->warningWindow($company->id, 'contract_expiry_warning_days', $request->filled('expiring_within_days') ? $request->integer('expiring_within_days') : null);

            if ($window === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('status', 'active')
                    ->whereNotNull('end_date')
                    ->whereDate('end_date', '>=', now()->toDateString())
                    ->whereDate('end_date', '<=', now()->addDays($window)->toDateString());
            }
        }

        return ContractResource::collection($query->orderByDesc('start_date')->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $contract): JsonResponse
    {
        $model = Contract::forCompany($company->id)->findOrFail($contract);
        $this->authorize('view', $model);

        return (new ContractResource($model))->response();
    }

    public function store(
        StoreContractRequest $request,
        Company $company,
        CreateContractAction $action,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('create', [Contract::class, $company]);

        $data = $request->validated();
        $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($data['employee_id']);
        abort_unless($reportAccess->canSeeEmployeeWithinAnyGrantedPermission(
            $request->user(),
            $company->id,
            ['contracts.manage'],
            $employee->id,
        ), 403);

        try {
            $model = $action->execute($employee, $data, $request->user()->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new ContractResource($model))->response()->setStatusCode(201);
    }

    public function update(UpdateContractRequest $request, Company $company, int $contract, UpdateContractAction $action): JsonResponse
    {
        $model = Contract::forCompany($company->id)->findOrFail($contract);
        $this->authorize('update', $model);

        try {
            $model = $action->execute($model, $request->validated());
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new ContractResource($model))->response();
    }

    public function replace(ReplaceContractRequest $request, Company $company, int $contract, ReplaceContractAction $action): JsonResponse
    {
        $model = Contract::forCompany($company->id)->findOrFail($contract);
        $this->authorize('update', $model);

        try {
            $new = $action->execute($model, $request->validated(), $request->user()->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new ContractResource($new))->response()->setStatusCode(201);
    }

    public function expire(Company $company, int $contract, ExpireContractAction $action): JsonResponse
    {
        $model = Contract::forCompany($company->id)->findOrFail($contract);
        $this->authorize('update', $model);

        try {
            $model = $action->execute($model);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new ContractResource($model))->response();
    }

    public function expireDue(
        Request $request,
        Company $company,
        ExpireDueContractsAction $action,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('create', [Contract::class, $company]);

        $employeeIds = $reportAccess->employeeIdsForAnyGrantedPermissions(
            $request->user(),
            $company->id,
            ['contracts.manage'],
        );

        return response()->json(['data' => ['expired_count' => $action->execute($company->id, $employeeIds)]]);
    }
}
