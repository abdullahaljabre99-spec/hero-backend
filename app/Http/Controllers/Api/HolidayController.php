<?php

namespace App\Http\Controllers\Api;

use App\Domain\Attendance\Models\Holiday;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\StoreHolidayRequest;
use App\Http\Resources\HolidayResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class HolidayController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Holiday::class);

        return HolidayResource::collection(
            Holiday::where('company_id', $company->id)->orderBy('date')->paginate()
        );
    }

    public function store(StoreHolidayRequest $request, Company $company)
    {
        $this->authorize('create', Holiday::class);

        $holiday = Holiday::create(array_merge($request->validated(), ['company_id' => $company->id]));

        return HolidayResource::make($holiday)->response()->setStatusCode(201);
    }

    public function destroy(Company $company, Holiday $holiday)
    {
        if ($holiday->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }

        $this->authorize('delete', $holiday);

        $holiday->delete();

        return response()->noContent();
    }
}
