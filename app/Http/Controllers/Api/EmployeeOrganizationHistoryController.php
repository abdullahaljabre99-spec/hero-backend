<?php

namespace App\Http\Controllers\Api;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Resources\EmployeeOrganizationHistoryResource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Read-only by design: this controller exposes no store/update/destroy
 * action. Every history row is created exclusively by
 * TransferEmployeeAction (via EmployeeController::transfer), never
 * directly through this endpoint — history must always be a byproduct of
 * an actual organizational change, never a freestanding writable record
 * (docs/DATABASE.md §7).
 */
class EmployeeOrganizationHistoryController extends Controller
{
    public function index(Request $request, Company $company, Employee $employee, ReportAccess $access)
    {
        if ($employee->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }

        $this->authorize('viewAny', EmployeeOrganizationHistory::class);

        $actor = $request->user();
        if (! $actor instanceof User || ! $access->canSeeEmployeeWithinAnyGrantedPermission(
            $actor,
            (int) $company->id,
            ['employees.organization_history.view', 'employees.view'],
            (int) $employee->id,
        )) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        return EmployeeOrganizationHistoryResource::collection(
            EmployeeOrganizationHistory::where('company_id', $company->id)
                ->where('employee_id', $employee->id)
                ->orderByDesc('effective_date')
                ->paginate($request->integer('per_page', 25))
        );
    }
}
