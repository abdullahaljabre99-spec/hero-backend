<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\ClearanceItemDefinition;
use App\Domain\Termination\Models\TerminationLeaveRule;
use App\Domain\Termination\Models\TerminationLiabilityCategory;
use App\Domain\Termination\Models\TerminationReason;
use App\Domain\Termination\Models\TerminationSetting;
use App\Domain\Termination\Services\TerminationConfigurationService;
use App\Domain\Termination\Services\TerminationSettingService;
use App\Http\Controllers\Api\Concerns\RendersTerminationErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Termination\ClearanceItemDefinitionRequest;
use App\Http\Requests\Termination\SyncTerminationLeaveTypesRequest;
use App\Http\Requests\Termination\SyncTerminationLiabilityCategoriesRequest;
use App\Http\Requests\Termination\TerminationReasonRequest;
use App\Http\Requests\Termination\UpdateTerminationSettingRequest;
use App\Http\Resources\ClearanceItemDefinitionResource;
use App\Http\Resources\TerminationReasonResource;
use Illuminate\Http\JsonResponse;

/** Company-defined vocabulary and policy for termination (ADR-39). Thin: validation + delegation. */
class TerminationConfigController extends Controller
{
    use RendersTerminationErrors;

    public function __construct(private readonly TerminationConfigurationService $config) {}

    public function showSettings(Company $company, TerminationSettingService $settings): JsonResponse
    {
        $this->authorize('viewAny', [TerminationSetting::class, $company]);

        return response()->json(['data' => $settings->forCompany($company->id)->only(['block_on_outstanding_liabilities', 'required_entitlements'])]);
    }

    public function updateSettings(UpdateTerminationSettingRequest $request, Company $company, TerminationSettingService $settings): JsonResponse
    {
        $this->authorize('create', [TerminationSetting::class, $company]);

        $setting = $settings->forCompany($company->id);
        $setting->update($request->validated());

        return response()->json(['data' => $setting->fresh()->only(['block_on_outstanding_liabilities', 'required_entitlements'])]);
    }

    public function reasons(Company $company): JsonResponse
    {
        $this->authorize('viewAny', [TerminationReason::class, $company]);

        return TerminationReasonResource::collection(TerminationReason::forCompany($company->id)->orderBy('id')->get())->response();
    }

    public function storeReason(TerminationReasonRequest $request, Company $company): JsonResponse
    {
        $this->authorize('create', [TerminationReason::class, $company]);

        try {
            $reason = $this->config->saveReason($company->id, $request->validated());
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new TerminationReasonResource($reason))->response()->setStatusCode(201);
    }

    public function updateReason(TerminationReasonRequest $request, Company $company, int $id): JsonResponse
    {
        $reason = TerminationReason::forCompany($company->id)->findOrFail($id);
        $this->authorize('update', $reason);

        try {
            $reason = $this->config->saveReason($company->id, $request->validated(), $reason);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new TerminationReasonResource($reason))->response();
    }

    public function definitions(Company $company): JsonResponse
    {
        $this->authorize('viewAny', [ClearanceItemDefinition::class, $company]);

        return ClearanceItemDefinitionResource::collection(ClearanceItemDefinition::forCompany($company->id)->orderBy('id')->get())->response();
    }

    public function storeDefinition(ClearanceItemDefinitionRequest $request, Company $company): JsonResponse
    {
        $this->authorize('create', [ClearanceItemDefinition::class, $company]);

        try {
            $definition = $this->config->saveDefinition($company->id, $request->validated());
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new ClearanceItemDefinitionResource($definition))->response()->setStatusCode(201);
    }

    public function updateDefinition(ClearanceItemDefinitionRequest $request, Company $company, int $id): JsonResponse
    {
        $definition = ClearanceItemDefinition::forCompany($company->id)->findOrFail($id);
        $this->authorize('update', $definition);

        try {
            $definition = $this->config->saveDefinition($company->id, $request->validated(), $definition);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new ClearanceItemDefinitionResource($definition))->response();
    }

    public function leaveTypes(Company $company): JsonResponse
    {
        $this->authorize('viewAny', [TerminationLeaveRule::class, $company]);

        return response()->json(['data' => ['leave_type_ids' => TerminationLeaveRule::forCompany($company->id)->orderBy('leave_type_id')->pluck('leave_type_id')]]);
    }

    public function syncLeaveTypes(SyncTerminationLeaveTypesRequest $request, Company $company): JsonResponse
    {
        $this->authorize('create', [TerminationLeaveRule::class, $company]);

        try {
            $ids = $this->config->syncLeaveTypes($company->id, $request->validated('leave_type_ids'));
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return response()->json(['data' => ['leave_type_ids' => $ids]]);
    }

    public function liabilityCategories(Company $company): JsonResponse
    {
        $this->authorize('viewAny', [TerminationLiabilityCategory::class, $company]);

        return response()->json(['data' => ['categories' => TerminationLiabilityCategory::forCompany($company->id)->orderBy('financial_request_type_id')->get(['financial_request_type_id', 'category'])]]);
    }

    public function syncLiabilityCategories(SyncTerminationLiabilityCategoriesRequest $request, Company $company): JsonResponse
    {
        $this->authorize('create', [TerminationLiabilityCategory::class, $company]);

        try {
            $rows = $this->config->syncLiabilityCategories($company->id, $request->validated('categories'));
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return response()->json(['data' => ['categories' => $rows]]);
    }
}
