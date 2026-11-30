<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Resources\EmployeeOrganizationHistoryResource;
use App\Http\Resources\SelfServiceProfileResource;
use Illuminate\Http\JsonResponse;

class ProfileController extends Controller
{
    use ResolvesSelfService;

    public function show(): JsonResponse
    {
        $employee = Employee::withoutGlobalScopes()
            ->where('company_id', $this->ctx()->companyId)
            ->with(['branch', 'department', 'section', 'job', 'manager'])
            ->findOrFail($this->ctx()->employeeId());

        return (new SelfServiceProfileResource($employee))->response();
    }

    /** Append-only organizational history of the employee themself. */
    public function organizationHistory(OwnRecordQuery $own): JsonResponse
    {
        $rows = $own->for(EmployeeOrganizationHistory::class, $this->ctx())
            ->orderByDesc('effective_date')->orderByDesc('id')
            ->paginate($this->perPage());

        return EmployeeOrganizationHistoryResource::collection($rows)->response();
    }
}
