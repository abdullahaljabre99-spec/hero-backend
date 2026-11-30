<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\Liability;
use App\Http\Controllers\Controller;
use App\Http\Resources\LiabilityResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LiabilityController extends Controller
{
    public function index(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', Liability::class);

        $query = Liability::forCompany($company->id);
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return LiabilityResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $liability): JsonResponse
    {
        $model = Liability::forCompany($company->id)->findOrFail($liability);
        $this->authorize('view', $model);

        return (new LiabilityResource($model))->response();
    }
}
