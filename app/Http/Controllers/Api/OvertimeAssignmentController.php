<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Overtime\ApproveOvertimeAssignmentAction;
use App\Application\Actions\Overtime\CancelOvertimeAssignmentAction;
use App\Application\Actions\Overtime\CreateOvertimeAssignmentAction;
use App\Application\Actions\Overtime\RejectOvertimeAssignmentAction;
use App\Application\Actions\Overtime\ReturnOvertimeAssignmentAction;
use App\Application\Actions\Overtime\SubmitOvertimeAssignmentAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Exceptions\OvertimeValidationException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Overtime\CancelOvertimeAssignmentRequest;
use App\Http\Requests\Overtime\RejectOvertimeAssignmentRequest;
use App\Http\Requests\Overtime\ReturnOvertimeAssignmentRequest;
use App\Http\Requests\Overtime\StoreOvertimeAssignmentRequest;
use App\Http\Resources\OvertimeAssignmentResource;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OvertimeAssignmentController extends Controller
{
    public function index(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', OvertimeAssignment::class);

        $filters = $request->validate([
            'employee_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:draft,pending_hr,approved,rejected,returned,cancelled'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $employeeIds = $access->employeeIdsForAnyGrantedPermissions(
            $request->user(),
            (int) $company->id,
            ['overtime.assignments.view'],
        );

        $assignments = OvertimeAssignment::forCompany($company->id)
            ->whereIn('employee_id', $employeeIds)
            ->with(['employee:id,company_id,employee_number,first_name,last_name,branch_id,department_id', 'employee.branch:id,name', 'result'])
            ->when(isset($filters['employee_id']), fn ($q) => $q->where('employee_id', $filters['employee_id']))
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['date_from']), fn ($q) => $q->whereDate('date', '>=', $filters['date_from']))
            ->when(isset($filters['date_to']), fn ($q) => $q->whereDate('date', '<=', $filters['date_to']))
            ->when(isset($filters['search']) && trim($filters['search']) !== '', function ($q) use ($filters) {
                $search = trim($filters['search']);
                $q->where(function ($query) use ($search) {
                    $query->where('task', 'like', '%'.$search.'%')
                        ->orWhere('reason', 'like', '%'.$search.'%')
                        ->orWhereHas('employee', function ($employeeQuery) use ($search) {
                            $employeeQuery->where('employee_number', 'like', '%'.$search.'%')
                                ->orWhere('first_name', 'like', '%'.$search.'%')
                                ->orWhere('last_name', 'like', '%'.$search.'%');
                        });
                });
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return OvertimeAssignmentResource::collection($assignments)->response();
    }

    public function store(StoreOvertimeAssignmentRequest $request, Company $company, CreateOvertimeAssignmentAction $action, ReportAccess $access): JsonResponse
    {
        $this->authorize('create', OvertimeAssignment::class);

        $data = $request->validated();
        abort_unless($access->canSeeEmployeeWithinGrantedPermissions(
            $request->user(),
            (int) $company->id,
            ['overtime.assignments.create'],
            (int) $data['employee_id'],
        ), 403);

        try {
            $assignment = $action->execute(
                companyId: $company->id,
                employeeId: (int) $data['employee_id'],
                date: Carbon::parse($data['date']),
                startTime: $data['start_time'],
                endTime: $data['end_time'],
                task: $data['task'] ?? null,
                reason: $data['reason'] ?? null,
                notes: $data['notes'] ?? null,
                attachmentPath: $data['attachment_path'] ?? null,
                actor: $request->user(),
                submit: $request->boolean('submit', true),
            );
        } catch (OvertimeValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new OvertimeAssignmentResource($assignment->load('employee.branch', 'result')))->response()->setStatusCode(201);
    }

    public function show(Company $company, int $overtimeAssignment): JsonResponse
    {
        $model = OvertimeAssignment::forCompany($company->id)
            ->with(['employee.branch', 'result'])
            ->findOrFail($overtimeAssignment);
        $this->authorize('view', $model);

        return (new OvertimeAssignmentResource($model))->response();
    }

    public function submit(Request $request, Company $company, int $overtimeAssignment, SubmitOvertimeAssignmentAction $action): JsonResponse
    {
        $model = OvertimeAssignment::forCompany($company->id)->findOrFail($overtimeAssignment);
        $this->authorize('submit', $model);

        try {
            $updated = $action->execute($company->id, $overtimeAssignment, $request->user());
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        }

        return (new OvertimeAssignmentResource($updated->load(['employee.branch', 'result'])))->response();
    }

    public function approve(Request $request, Company $company, int $overtimeAssignment, ApproveOvertimeAssignmentAction $action): JsonResponse
    {
        $model = OvertimeAssignment::forCompany($company->id)->findOrFail($overtimeAssignment);
        $this->authorize('approve', $model);

        try {
            $updated = $action->execute($company->id, $overtimeAssignment, $request->user());
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        } catch (OvertimeValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new OvertimeAssignmentResource($updated->load(['employee.branch', 'result'])))->response();
    }

    public function reject(RejectOvertimeAssignmentRequest $request, Company $company, int $overtimeAssignment, RejectOvertimeAssignmentAction $action): JsonResponse
    {
        $model = OvertimeAssignment::forCompany($company->id)->findOrFail($overtimeAssignment);
        $this->authorize('reject', $model);

        try {
            $updated = $action->execute($company->id, $overtimeAssignment, $request->user(), $request->validated()['decision_reason']);
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        }

        return (new OvertimeAssignmentResource($updated->load(['employee.branch', 'result'])))->response();
    }

    public function return(ReturnOvertimeAssignmentRequest $request, Company $company, int $overtimeAssignment, ReturnOvertimeAssignmentAction $action): JsonResponse
    {
        $model = OvertimeAssignment::forCompany($company->id)->findOrFail($overtimeAssignment);
        $this->authorize('return', $model);

        try {
            $updated = $action->execute($company->id, $overtimeAssignment, $request->user(), $request->validated()['decision_reason']);
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        }

        return (new OvertimeAssignmentResource($updated->load(['employee.branch', 'result'])))->response();
    }

    public function cancel(CancelOvertimeAssignmentRequest $request, Company $company, int $overtimeAssignment, CancelOvertimeAssignmentAction $action): JsonResponse
    {
        $model = OvertimeAssignment::forCompany($company->id)->findOrFail($overtimeAssignment);
        $this->authorize('cancel', $model);

        try {
            $updated = $action->execute($company->id, $overtimeAssignment, $request->user(), $request->validated()['cancellation_reason'] ?? null);
        } catch (OvertimeTransitionException $e) {
            return response()->json(['error' => 'invalid_overtime_transition', 'message' => $e->getMessage()], 409);
        }

        return (new OvertimeAssignmentResource($updated->load(['employee.branch', 'result'])))->response();
    }
}
