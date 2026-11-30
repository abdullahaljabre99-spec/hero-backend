<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Http\Controllers\Controller;
use App\Http\Requests\FinancialRequest\StoreFinancialRequestTypeRequest;
use App\Http\Resources\FinancialRequestTypeResource;
use Illuminate\Http\JsonResponse;

class FinancialRequestTypeController extends Controller
{
    public function index(Company $company): JsonResponse
    {
        $this->authorize('viewAny', FinancialRequestType::class);

        return FinancialRequestTypeResource::collection(
            FinancialRequestType::forCompany($company->id)->orderBy('name')->get()
        )->response();
    }

    public function store(StoreFinancialRequestTypeRequest $request, Company $company): JsonResponse
    {
        $this->authorize('create', FinancialRequestType::class);

        $type = FinancialRequestType::create(array_merge($request->validated(), ['company_id' => $company->id]));

        return (new FinancialRequestTypeResource($type))->response()->setStatusCode(201);
    }

    public function update(StoreFinancialRequestTypeRequest $request, Company $company, int $financialRequestType): JsonResponse
    {
        $type = FinancialRequestType::forCompany($company->id)->findOrFail($financialRequestType);
        $this->authorize('update', $type);

        $type->update($request->validated());

        return (new FinancialRequestTypeResource($type))->response();
    }
}
