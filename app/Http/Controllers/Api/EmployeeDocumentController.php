<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Lifecycle\CreateEmployeeDocumentAction;
use App\Application\Actions\Lifecycle\ExpireDueEmployeeDocumentsAction;
use App\Application\Actions\Lifecycle\ExpireEmployeeDocumentAction;
use App\Application\Actions\Lifecycle\ReplaceEmployeeDocumentAction;
use App\Application\Actions\Lifecycle\UpdateEmployeeDocumentAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Lifecycle\Services\LifecycleSettingService;
use App\Http\Controllers\Api\Concerns\RendersLifecycleErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\ReplaceEmployeeDocumentRequest;
use App\Http\Requests\Lifecycle\StoreEmployeeDocumentRequest;
use App\Http\Requests\Lifecycle\UpdateEmployeeDocumentRequest;
use App\Http\Resources\EmployeeDocumentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeDocumentController extends Controller
{
    use RendersLifecycleErrors;

    public function index(
        Request $request,
        Company $company,
        LifecycleSettingService $settings,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('viewAny', [EmployeeDocument::class, $company]);

        $query = EmployeeDocument::forCompany($company->id)->whereIn(
            'employee_id',
            $reportAccess->employeeIdsForAnyGrantedPermissions(
                $request->user(),
                $company->id,
                ['employee_documents.view', 'employee_documents.manage'],
            ),
        );

        foreach (['employee_id', 'document_type_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->integer($filter));
            }
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Expiry-aware listing; see ContractController::index for the window rule.
        if ($request->boolean('expiring') || $request->filled('expiring_within_days')) {
            $window = $settings->warningWindow($company->id, 'document_expiry_warning_days', $request->filled('expiring_within_days') ? $request->integer('expiring_within_days') : null);

            if ($window === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('status', 'active')
                    ->whereNotNull('expiry_date')
                    ->whereDate('expiry_date', '>=', now()->toDateString())
                    ->whereDate('expiry_date', '<=', now()->addDays($window)->toDateString());
            }
        }

        return EmployeeDocumentResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $employeeDocument): JsonResponse
    {
        $model = EmployeeDocument::forCompany($company->id)->findOrFail($employeeDocument);
        $this->authorize('view', $model);

        return (new EmployeeDocumentResource($model))->response();
    }

    public function store(
        StoreEmployeeDocumentRequest $request,
        Company $company,
        CreateEmployeeDocumentAction $action,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('create', [EmployeeDocument::class, $company]);

        $data = $request->validated();
        $employee = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($data['employee_id']);
        abort_unless($reportAccess->canSeeEmployeeWithinAnyGrantedPermission(
            $request->user(),
            $company->id,
            ['employee_documents.manage'],
            $employee->id,
        ), 403);
        $type = DocumentType::forCompany($company->id)->findOrFail($data['document_type_id']);

        try {
            $model = $action->execute($employee, $type, $data, $request->user()->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new EmployeeDocumentResource($model))->response()->setStatusCode(201);
    }

    public function update(UpdateEmployeeDocumentRequest $request, Company $company, int $employeeDocument, UpdateEmployeeDocumentAction $action): JsonResponse
    {
        $model = EmployeeDocument::forCompany($company->id)->findOrFail($employeeDocument);
        $this->authorize('update', $model);

        try {
            $model = $action->execute($model, $request->validated());
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new EmployeeDocumentResource($model))->response();
    }

    public function replace(ReplaceEmployeeDocumentRequest $request, Company $company, int $employeeDocument, ReplaceEmployeeDocumentAction $action): JsonResponse
    {
        $model = EmployeeDocument::forCompany($company->id)->findOrFail($employeeDocument);
        $this->authorize('update', $model);

        try {
            $new = $action->execute($model, $request->validated(), $request->user()->id);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new EmployeeDocumentResource($new))->response()->setStatusCode(201);
    }

    public function expire(Company $company, int $employeeDocument, ExpireEmployeeDocumentAction $action): JsonResponse
    {
        $model = EmployeeDocument::forCompany($company->id)->findOrFail($employeeDocument);
        $this->authorize('update', $model);

        try {
            $model = $action->execute($model);
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new EmployeeDocumentResource($model))->response();
    }

    public function expireDue(
        Request $request,
        Company $company,
        ExpireDueEmployeeDocumentsAction $action,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('create', [EmployeeDocument::class, $company]);

        $employeeIds = $reportAccess->employeeIdsForAnyGrantedPermissions(
            $request->user(),
            $company->id,
            ['employee_documents.manage'],
        );

        return response()->json(['data' => ['expired_count' => $action->execute($company->id, $employeeIds)]]);
    }
}
