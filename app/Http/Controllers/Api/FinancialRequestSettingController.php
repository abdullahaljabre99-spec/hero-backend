<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequestSetting;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialRequestSettingController extends Controller
{
    public function show(Company $company): JsonResponse
    {
        $this->authorize('viewAny', [FinancialRequest::class, $company]);
        $setting = FinancialRequestSetting::forCompany($company->id)->first()
            ?? FinancialRequestSetting::create(['company_id' => $company->id]);

        return response()->json(['data' => $this->payload($setting)]);
    }

    public function update(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', [FinancialRequest::class, $company]);
        $data = $request->validate([
            'require_active_employment' => ['sometimes', 'boolean'],
            'minimum_service_months' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'minimum_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'maximum_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'block_if_active_liability' => ['sometimes', 'boolean'],
            'max_open_requests' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $setting = FinancialRequestSetting::forCompany($company->id)->first()
            ?? FinancialRequestSetting::create(['company_id' => $company->id]);
        $setting->update($data);

        return response()->json(['data' => $this->payload($setting->fresh())]);
    }

    private function payload(FinancialRequestSetting $setting): array
    {
        return [
            'require_active_employment' => (bool) $setting->require_active_employment,
            'minimum_service_months' => $setting->minimum_service_months,
            'minimum_amount' => $setting->minimum_amount,
            'maximum_amount' => $setting->maximum_amount,
            'currency' => $setting->currency,
            'block_if_active_liability' => (bool) $setting->block_if_active_liability,
            'max_open_requests' => $setting->max_open_requests,
        ];
    }
}
