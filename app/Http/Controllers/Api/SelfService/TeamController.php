<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Actions\FinancialRequest\CreateFinancialRequestAction;
use App\Application\Actions\FinancialRequest\TransitionFinancialRequestAction;
use App\Application\Actions\Leave\LeaveApprovalCoordinator;
use App\Application\Services\TeamScopeService;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\UnauthorizedApproverException;
use App\Domain\Workflow\Exceptions\WorkflowRequiredException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttendanceDailyResultResource;
use App\Http\Resources\FinancialRequestResource;
use App\Http\Resources\LeaveRequestResource;
use App\Http\Resources\OvertimeAssignmentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manager self-service. Scope is the caller's direct reports in their own
 * company, derived server-side. Anything outside it is a 404; the manager is
 * never inside their own scope, so they cannot act on their own request here.
 */
class TeamController extends Controller
{
    use ResolvesSelfService;

    public function __construct(private readonly TeamScopeService $scope) {}

    public function employees(): JsonResponse
    {
        $rows = Employee::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->whereIn('id', $this->teamIds())->with(['department', 'job'])->orderBy('employee_number')
            ->paginate($this->perPage());

        return response()->json([
            'data' => $rows->getCollection()->map(fn ($e) => [
                'id' => $e->id,
                'employee_number' => $e->employee_number,
                'first_name' => $e->first_name,
                'last_name' => $e->last_name,
                'status' => $e->status,
                'department' => $e->department?->name,
                'job' => $e->job?->title,
                'manager_id' => $e->manager_id,
            ])->values(),
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()],
        ]);
    }

    public function attendance(Request $request): JsonResponse
    {
        $request->validate(['employee_id' => ['nullable', 'integer'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);

        $rows = AttendanceDailyResult::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->whereIn('employee_id', $this->scoped($request))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->date('to')))
            ->orderByDesc('date')->paginate($this->perPage());

        return AttendanceDailyResultResource::collection($rows)->response();
    }

    public function leaveRequests(Request $request): JsonResponse
    {
        $rows = LeaveRequest::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->whereIn('employee_id', $this->scoped($request))
            ->with(['leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('id')->paginate($this->perPage());

        return LeaveRequestResource::collection($rows)->response();
    }

    public function overtimeAssignments(Request $request): JsonResponse
    {
        $rows = OvertimeAssignment::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->whereIn('employee_id', $this->scoped($request))->with('result')
            ->orderByDesc('date')->paginate($this->perPage());

        return OvertimeAssignmentResource::collection($rows)->response();
    }

    public function financialRequests(Request $request): JsonResponse
    {
        $rows = FinancialRequest::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->whereIn('employee_id', $this->scoped($request))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('id')->paginate($this->perPage());

        return FinancialRequestResource::collection($rows)->response();
    }

    public function showFinancialRequest(int $financialRequest): JsonResponse
    {
        return (new FinancialRequestResource($this->teamFinancialRequest($financialRequest)))->response();
    }

    public function storeFinancialRequest(Request $request, CreateFinancialRequestAction $action): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'financial_request_type_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'reason' => ['required', 'string', 'max:2000'],
            'request_date' => ['required', 'date'],
            'installments_count' => ['required', 'integer', 'min:1'],
            'installment_amount' => ['required', 'numeric', 'gt:0'],
            'first_installment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_unless(in_array((int) $data['employee_id'], $this->teamIds(), true), 404);

        $employee = Employee::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->findOrFail((int) $data['employee_id']);
        $type = FinancialRequestType::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->findOrFail((int) $data['financial_request_type_id']);

        try {
            $model = $action->execute(
                $employee, $type, (string) $data['amount'], $data['currency'], $data['reason'], $data['request_date'],
                (int) $data['installments_count'], (string) $data['installment_amount'], $data['first_installment_date'],
                null, $data['notes'] ?? null, (int) $request->user()->id,
            );
        } catch (FinancialRequestException $e) {
            return $this->financialRequestError($e);
        }

        return (new FinancialRequestResource($model))->response()->setStatusCode(201);
    }

    public function submitFinancialRequest(
        int $financialRequest,
        TransitionFinancialRequestAction $action,
    ): JsonResponse {
        $model = $this->teamFinancialRequest($financialRequest);

        try {
            return (new FinancialRequestResource($action->submit($model)))->response();
        } catch (FinancialRequestException $e) {
            return $this->financialRequestError($e);
        }
    }

    public function cancelFinancialRequest(
        int $financialRequest,
        TransitionFinancialRequestAction $action,
    ): JsonResponse {
        $model = $this->teamFinancialRequest($financialRequest);

        try {
            return (new FinancialRequestResource($action->cancel($model)))->response();
        } catch (FinancialRequestException $e) {
            return $this->financialRequestError($e);
        }
    }

    public function approveLeave(Request $request, int $leaveRequest, LeaveApprovalCoordinator $coordinator): JsonResponse
    {
        $data = $request->validate(['expected_step_order' => ['nullable', 'integer', 'min:1']]);
        $model = $this->teamLeave($leaveRequest);

        try {
            $updated = $coordinator->approve(
                $this->ctx()->companyId,
                (int) $model->id,
                $request->user(),
                isset($data['expected_step_order']) ? (int) $data['expected_step_order'] : null,
            );
        } catch (LeaveTransitionException $e) {
            return $this->workflowError($e);
        } catch (\Throwable $e) {
            return $this->workflowError($e);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }

    public function rejectLeave(Request $request, int $leaveRequest, LeaveApprovalCoordinator $coordinator): JsonResponse
    {
        $data = $request->validate([
            'decision_reason' => ['required', 'string', 'max:2000'],
            'expected_step_order' => ['nullable', 'integer', 'min:1'],
        ]);
        $model = $this->teamLeave($leaveRequest);

        try {
            $updated = $coordinator->reject(
                $this->ctx()->companyId,
                (int) $model->id,
                $request->user(),
                $data['decision_reason'],
                isset($data['expected_step_order']) ? (int) $data['expected_step_order'] : null,
            );
        } catch (LeaveTransitionException $e) {
            return $this->workflowError($e);
        } catch (\Throwable $e) {
            return $this->workflowError($e);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }

    /** @return list<int> */
    private function teamIds(): array
    {
        return $this->scope->directReportIds($this->ctx()->companyId, $this->ctx()->employeeId());
    }

    /**
     * Team ids, optionally narrowed to one employee that MUST be in the team.
     *
     * @return list<int>
     */
    private function scoped(Request $request): array
    {
        $team = $this->teamIds();

        if ($request->filled('employee_id')) {
            abort_unless(in_array($request->integer('employee_id'), $team, true), 404);

            return [$request->integer('employee_id')];
        }

        return $team;
    }

    private function teamLeave(int $leaveRequest): LeaveRequest
    {
        $model = LeaveRequest::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)->findOrFail($leaveRequest);
        abort_unless(in_array((int) $model->employee_id, $this->teamIds(), true), 404);

        return $model;
    }

    private function teamFinancialRequest(int $financialRequest): FinancialRequest
    {
        $model = FinancialRequest::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)->findOrFail($financialRequest);
        abort_unless(in_array((int) $model->employee_id, $this->teamIds(), true), 404);

        return $model;
    }

    private function financialRequestError(FinancialRequestException $e): JsonResponse
    {
        $status = in_array($e->code, ['financial_request_invalid_installment_plan', 'financial_request_ineligible'], true)
            ? 422
            : 409;

        return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $status);
    }

    private function workflowError(\Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof UnauthorizedApproverException => response()->json(['error' => 'not_the_assigned_approver', 'message' => $e->getMessage()], 403),
            $e instanceof ApproverNotResolvedException => response()->json(['error' => 'approver_not_resolved', 'message' => $e->getMessage()], 422),
            $e instanceof WorkflowRequiredException => response()->json(['error' => 'workflow_required', 'message' => $e->getMessage()], 409),
            $e instanceof WorkflowStepMismatchException,
            $e instanceof InvalidWorkflowTransitionException,
            $e instanceof LeaveTransitionException => response()->json(['error' => 'workflow_step_conflict', 'message' => $e->getMessage()], 409),
            default => throw $e,
        };
    }
}
