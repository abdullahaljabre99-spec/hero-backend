<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollSetting;
use App\Domain\Payroll\Services\PayrollSettingService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\UpdatePayrollSettingRequest;
use App\Http\Resources\PayrollSettingResource;
use Illuminate\Http\JsonResponse;

class PayrollSettingController extends Controller
{
    public function show(Company $company, PayrollSettingService $service): JsonResponse
    {
        $this->authorize('view', [PayrollSetting::class, $company]);

        $setting = $service->forCompany($company->id);

        return (new PayrollSettingResource($setting))->response();
    }

    public function update(UpdatePayrollSettingRequest $request, Company $company, PayrollSettingService $service): JsonResponse
    {
        $this->authorize('update', [PayrollSetting::class, $company]);

        $setting = $service->forCompany($company->id);
        $setting->update($request->validated());

        return (new PayrollSettingResource($setting->fresh()))->response();
    }
}
