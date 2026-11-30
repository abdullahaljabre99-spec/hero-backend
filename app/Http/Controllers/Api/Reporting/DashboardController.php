<?php

namespace App\Http\Controllers\Api\Reporting;

use App\Application\DTOs\Reporting\ReportFilters;
use App\Application\Services\Reporting\DashboardService;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reporting\DashboardRequest;
use App\Http\Resources\DashboardResource;

class DashboardController extends Controller
{
    public function show(DashboardRequest $request, Company $company, DashboardService $dashboard): DashboardResource
    {
        $filters = ReportFilters::fromValidated($request->validated());

        return new DashboardResource($dashboard->indicators($request->user(), $company->id, $filters) + ['filters' => $filters->toArray()]);
    }
}
