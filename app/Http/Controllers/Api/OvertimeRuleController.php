<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Overtime\Models\OvertimeRule;
use App\Domain\Overtime\Services\OvertimeRuleService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Overtime\UpdateOvertimeRuleRequest;
use App\Http\Resources\OvertimeRuleResource;
use Illuminate\Http\JsonResponse;

/**
 * Singleton per-company config resource (mirrors CompanySettingController's
 * show+update-only shape, no index/store/destroy — there is exactly one
 * rule row per company, auto-created on first read by OvertimeRuleService).
 */
class OvertimeRuleController extends Controller
{
    public function show(Company $company, OvertimeRuleService $service): JsonResponse
    {
        $this->authorize('view', OvertimeRule::class);

        $rule = $service->forCompany($company->id);

        return (new OvertimeRuleResource($rule))
            ->response()
            ->setStatusCode(200);
    }

    public function update(UpdateOvertimeRuleRequest $request, Company $company, OvertimeRuleService $service): JsonResponse
    {
        $this->authorize('update', OvertimeRule::class);

        $rule = $service->forCompany($company->id);
        $rule->update($request->validated());

        return (new OvertimeRuleResource($rule->fresh()))
            ->response()
            ->setStatusCode(200);
    }
}
