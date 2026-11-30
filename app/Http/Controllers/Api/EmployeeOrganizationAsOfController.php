<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Services\EmployeeOrganizationAsOfService;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Historical reporting context: the organization an employee had on a given
 * date, derived from the append-only organization history (never from the
 * current snapshot). Read-only; same authorization as reading the employee.
 */
class EmployeeOrganizationAsOfController extends Controller
{
    public function show(Request $request, Company $company, int $employee, EmployeeOrganizationAsOfService $service): JsonResponse
    {
        $request->validate(['date' => ['required', 'date']]);

        $subject = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($employee);
        $this->authorize('view', $subject);

        $date = CarbonImmutable::parse($request->input('date'))->toDateString();

        return response()->json(['data' => ['employee_id' => $subject->id, 'as_of' => $date] + $service->forDate($subject, $date)]);
    }
}
