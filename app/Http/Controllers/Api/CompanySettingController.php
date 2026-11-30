<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Company\UpdateCompanySettingRequest;
use App\Http\Resources\CompanySettingResource;

class CompanySettingController extends Controller
{
    public function show(Company $company)
    {
        $settings = $company->settings ?? abort(404, 'Company settings have not been initialised.');
        $this->authorize('view', $settings);

        return CompanySettingResource::make($company->settings);
    }

    public function update(UpdateCompanySettingRequest $request, Company $company)
    {
        $settings = $company->settings ?? abort(404, 'Company settings have not been initialised.');
        $this->authorize('update', $settings);

        $company->settings->update($request->validated());

        return CompanySettingResource::make($company->settings->fresh());
    }
}
