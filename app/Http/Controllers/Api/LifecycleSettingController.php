<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\LifecycleSetting;
use App\Domain\Lifecycle\Services\LifecycleSettingService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\UpdateLifecycleSettingRequest;
use App\Http\Resources\LifecycleSettingResource;
use Illuminate\Http\JsonResponse;

class LifecycleSettingController extends Controller
{
    public function show(Company $company, LifecycleSettingService $settings): JsonResponse
    {
        $this->authorize('viewAny', [LifecycleSetting::class, $company]);

        return (new LifecycleSettingResource($settings->forCompany($company->id)))->response();
    }

    public function update(UpdateLifecycleSettingRequest $request, Company $company, LifecycleSettingService $settings): JsonResponse
    {
        $setting = $settings->forCompany($company->id);
        $this->authorize('update', $setting);

        $setting->update($request->validated());

        return (new LifecycleSettingResource($setting->fresh()))->response();
    }
}
