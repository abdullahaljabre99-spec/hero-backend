<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Shift\Models\Shift;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\StoreShiftRequest;
use App\Http\Requests\Shift\UpdateShiftRequest;
use App\Http\Resources\ShiftResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Explicit company_id queries throughout, not ->scoped(), matching the
 * Employee Core precedent (see EmployeeController's class doc) — no
 * Company::shifts() relation exists to depend on.
 */
class ShiftController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Shift::class);

        return ShiftResource::collection(
            Shift::where('company_id', $company->id)->paginate()
        );
    }

    public function store(StoreShiftRequest $request, Company $company)
    {
        $this->authorize('create', Shift::class);

        $shift = Shift::create(array_merge($request->validated(), ['company_id' => $company->id]));

        return ShiftResource::make($shift)->response()->setStatusCode(201);
    }

    public function show(Company $company, Shift $shift)
    {
        $this->assertBelongsToCompany($company, $shift);
        $this->authorize('view', $shift);

        return ShiftResource::make($shift);
    }

    public function update(UpdateShiftRequest $request, Company $company, Shift $shift)
    {
        $this->assertBelongsToCompany($company, $shift);
        $this->authorize('update', $shift);

        $shift->update($request->validated());

        return ShiftResource::make($shift->fresh());
    }

    /**
     * Soft delete permitted here — shifts are reference/config data
     * (ADR-6), unlike Employee.
     */
    public function destroy(Company $company, Shift $shift)
    {
        $this->assertBelongsToCompany($company, $shift);
        $this->authorize('delete', $shift);

        $shift->delete();

        return response()->noContent();
    }

    private function assertBelongsToCompany(Company $company, Shift $shift): void
    {
        if ($shift->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }
    }
}
