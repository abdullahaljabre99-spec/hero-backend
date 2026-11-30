<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Unit;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\StoreUnitRequest;
use App\Http\Requests\Organization\UpdateUnitRequest;
use App\Http\Resources\UnitResource;

class UnitController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Unit::class);

        return UnitResource::collection(
            $company->units()->paginate()
        );
    }

    public function store(StoreUnitRequest $request, Company $company)
    {
        $this->authorize('create', Unit::class);

        $unit = $company->units()->create($request->validated());

        return UnitResource::make($unit)->response()->setStatusCode(201);
    }

    public function show(Company $company, Unit $unit)
    {
        $this->authorize('view', $unit);

        return UnitResource::make($unit);
    }

    public function update(UpdateUnitRequest $request, Company $company, Unit $unit)
    {
        $this->authorize('update', $unit);

        $unit->update($request->validated());

        return UnitResource::make($unit->fresh());
    }

    public function destroy(Company $company, Unit $unit)
    {
        $this->authorize('delete', $unit);

        $unit->delete();

        return response()->json(null, 204);
    }
}
