<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Shift\Models\WorkSchedule;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\StoreWorkScheduleRequest;
use App\Http\Requests\Shift\UpdateWorkScheduleRequest;
use App\Http\Resources\WorkScheduleResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class WorkScheduleController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', WorkSchedule::class);

        return WorkScheduleResource::collection(
            WorkSchedule::where('company_id', $company->id)->paginate()
        );
    }

    public function store(StoreWorkScheduleRequest $request, Company $company)
    {
        $this->authorize('create', WorkSchedule::class);

        $workSchedule = WorkSchedule::create(array_merge($request->validated(), ['company_id' => $company->id]));

        return WorkScheduleResource::make($workSchedule)->response()->setStatusCode(201);
    }

    public function show(Company $company, WorkSchedule $workSchedule)
    {
        $this->assertBelongsToCompany($company, $workSchedule);
        $this->authorize('view', $workSchedule);

        return WorkScheduleResource::make($workSchedule);
    }

    public function update(UpdateWorkScheduleRequest $request, Company $company, WorkSchedule $workSchedule)
    {
        $this->assertBelongsToCompany($company, $workSchedule);
        $this->authorize('update', $workSchedule);

        $workSchedule->update($request->validated());

        return WorkScheduleResource::make($workSchedule->fresh());
    }

    public function destroy(Company $company, WorkSchedule $workSchedule)
    {
        $this->assertBelongsToCompany($company, $workSchedule);
        $this->authorize('delete', $workSchedule);

        $workSchedule->delete();

        return response()->noContent();
    }

    private function assertBelongsToCompany(Company $company, WorkSchedule $workSchedule): void
    {
        if ($workSchedule->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }
    }
}
