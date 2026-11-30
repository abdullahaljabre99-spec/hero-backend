<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Shift\AssignScheduleAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shift\AssignScheduleRequest;
use App\Http\Resources\EmployeeScheduleAssignmentResource;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * No update/destroy: assignments are append-only (see the migration's
 * docblock) — a schedule change goes through store() again, which closes
 * the previous open-ended row via AssignScheduleAction rather than
 * editing it in place.
 */
class EmployeeScheduleAssignmentController extends Controller
{
    public function index(Company $company, Employee $employee)
    {
        $this->assertBelongsToCompany($company, $employee);
        $this->authorize('viewAny', [EmployeeScheduleAssignment::class, $employee]);

        return EmployeeScheduleAssignmentResource::collection(
            EmployeeScheduleAssignment::where('company_id', $company->id)
                ->where('employee_id', $employee->id)
                ->orderByDesc('effective_date')
                ->paginate()
        );
    }

    public function store(AssignScheduleRequest $request, Company $company, Employee $employee, AssignScheduleAction $action)
    {
        $this->assertBelongsToCompany($company, $employee);
        $this->authorize('create', [EmployeeScheduleAssignment::class, $employee]);

        $assignment = $action->execute($employee, $request->validated());

        return EmployeeScheduleAssignmentResource::make($assignment)->response()->setStatusCode(201);
    }

    private function assertBelongsToCompany(Company $company, Employee $employee): void
    {
        if ($employee->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }
    }
}
