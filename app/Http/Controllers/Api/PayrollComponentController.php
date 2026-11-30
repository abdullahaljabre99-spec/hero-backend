<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Payroll\CreatePayrollComponentAction;
use App\Application\Actions\Payroll\DeactivatePayrollComponentAction;
use App\Application\Actions\Payroll\UpdatePayrollComponentAction;
use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\StorePayrollComponentRequest;
use App\Http\Requests\Payroll\UpdatePayrollComponentRequest;
use App\Http\Resources\PayrollComponentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollComponentController extends Controller
{
    public function index(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', [PayrollComponent::class, $company]);

        $components = PayrollComponent::forCompany($company->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 50));

        return PayrollComponentResource::collection($components)->response();
    }

    public function store(StorePayrollComponentRequest $request, Company $company, CreatePayrollComponentAction $action): JsonResponse
    {
        $this->authorize('create', [PayrollComponent::class, $company]);

        try {
            $component = $action->execute($company->id, $request->validated());
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new PayrollComponentResource($component))->response()->setStatusCode(201);
    }

    public function show(Company $company, int $payrollComponent): JsonResponse
    {
        $component = PayrollComponent::forCompany($company->id)->findOrFail($payrollComponent);
        $this->authorize('view', $component);

        return (new PayrollComponentResource($component))->response();
    }

    public function update(UpdatePayrollComponentRequest $request, Company $company, int $payrollComponent, UpdatePayrollComponentAction $action): JsonResponse
    {
        $component = PayrollComponent::forCompany($company->id)->findOrFail($payrollComponent);
        $this->authorize('update', $component);

        try {
            $updated = $action->execute($component, $request->validated());
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new PayrollComponentResource($updated))->response();
    }

    public function deactivate(Company $company, int $payrollComponent, DeactivatePayrollComponentAction $action): JsonResponse
    {
        $component = PayrollComponent::forCompany($company->id)->findOrFail($payrollComponent);
        $this->authorize('update', $component);

        $updated = $action->execute($component);

        return (new PayrollComponentResource($updated))->response();
    }
}
