<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Overtime\ApproveOvertimeHoursAction;
use App\Application\Actions\Overtime\CalculateOvertimeResultAction;
use App\Application\Actions\Overtime\RejectOvertimeHoursAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Exceptions\OvertimeValidationException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Overtime\ApproveOvertimeHoursRequest;
use App\Http\Requests\Overtime\RejectOvertimeHoursRequest;
use App\Http\Resources\OvertimeResultResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OvertimeResultController extends Controller
{
    public function index(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', OvertimeResult::class);

        $filters = $request->validate([
            'employee_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:pending_calculation,insufficient_evidence,pending_hours_approval,rejected,approved_for_payroll,paid,closed'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $employeeIds = $access->employeeIdsForAnyGrantedPermissions(
            $request->user(),
            (int) $company->id,
            ['overtime.results.view'],
        );

        $results = OvertimeResult::forCompany($company->id)
            ->whereIn('employee_id', $employeeIds)
            ->with([
                'employee:id,company_id,employee_number,first_name,last_name,branch_id,department_id',
                'employee.branch:id,name',
                'assignment:id,company_id,employee_id,date,task,reason,start_time,end_time,expected_minutes,status',
            ])
            ->when(isset($filters['employee_id']), fn ($q) => $q->where('employee_id', $filters['employee_id']))
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['date_from']), fn ($q) => $q->whereDate('date', '>=', $filters['date_from']))
            ->when(isset($filters['date_to']), fn ($q) => $q->whereDate('date', '<=', $filters['date_to']))
            ->when(isset($filters['search']) && trim($filters['search']) !== '', function ($q) use ($filters) {
                $search = trim($filters['search']);
                $q->where(function ($query) use ($search) {
                    $query->whereHas('employee', function ($employeeQuery) use ($search) {
                        $employeeQuery->where('employee_number', 'like', '%'.$search.'%')
                            ->orWhere('first_name', 'like', '%'.$search.'%')
                            ->orWhere('last_name', 'like', '%'.$search.'%');
                    })->orWhereHas('assignment', function ($assignmentQuery) use ($search) {
                        $assignmentQuery->where('task', 'like', '%'.$search.'%')
                            ->orWhere('reason', 'like', '%'.$search.'%');
                    });
                });
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return OvertimeResultResource::collection($results)->response();
    }

    public function show(Company $company, int $overtimeResult): JsonResponse
    {
        $model = OvertimeResult::forCompany($company->id)
            ->with(['employee.branch', 'assignment'])
            ->findOrFail($overtimeResult);
        $this->authorize('view', $model);

        return (new OvertimeResultResource($model))->response();
    }

    /**
     * Triggers/re-triggers the actual-overtime calculation for an
     * approved assignment (docs/WORKFLOWS.md §11 "Actual Calculation").
     * Route-scoped by assignment id since a result does not exist until
     * this is called at least once.
     */
    public function calculate(
        Request $request,
        Company $company,
        int $overtimeAssignment,
        CalculateOvertimeResultAction $action,
    ): JsonResponse {
        $assignment = OvertimeAssignment::forCompany($company->id)
            ->findOrFail($overtimeAssignment);
        $this->authorize('calculate', [OvertimeResult::class, $assignment]);

        try {
            $result = $action->execute($company->id, $overtimeAssignment, $request->user());
        } catch (OvertimeValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        }

        return (new OvertimeResultResource($result->load(['employee.branch', 'assignment'])))->response();
    }

    public function approveHours(ApproveOvertimeHoursRequest $request, Company $company, int $overtimeResult, ApproveOvertimeHoursAction $action): JsonResponse
    {
        $model = OvertimeResult::forCompany($company->id)->findOrFail($overtimeResult);
        $this->authorize('approveHours', $model);

        try {
            $updated = $action->execute(
                $company->id,
                $overtimeResult,
                $request->user(),
                $request->validated()['approved_minutes'] ?? null,
            );
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        } catch (OvertimeValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new OvertimeResultResource($updated->load(['employee.branch', 'assignment'])))->response();
    }

    public function rejectHours(RejectOvertimeHoursRequest $request, Company $company, int $overtimeResult, RejectOvertimeHoursAction $action): JsonResponse
    {
        $model = OvertimeResult::forCompany($company->id)->findOrFail($overtimeResult);
        $this->authorize('rejectHours', $model);

        try {
            $updated = $action->execute($company->id, $overtimeResult, $request->user(), $request->validated()['rejection_reason']);
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        }

        return (new OvertimeResultResource($updated->load(['employee.branch', 'assignment'])))->response();
    }
}
