<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Leave\LeaveApprovalCoordinator;
use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Application\Services\Leave\LeaveScopeResolver;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\UnauthorizedApproverException;
use App\Domain\Workflow\Exceptions\WorkflowRequiredException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Leave\ApproveLeaveRequestRequest;
use App\Http\Requests\Leave\CancelLeaveRequestRequest;
use App\Http\Requests\Leave\RejectLeaveRequestRequest;
use App\Http\Requests\Leave\ResubmitLeaveRequestRequest;
use App\Http\Requests\Leave\ReturnLeaveRequestRequest;
use App\Http\Requests\Leave\StoreLeaveRequestRequest;
use App\Http\Resources\LeaveRequestResource;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveRequestController extends Controller
{
    public function index(Request $request, int $company, LeaveScopeResolver $scope): JsonResponse
    {
        $this->authorize('viewAny', LeaveRequest::class);

        $requests = LeaveRequest::forCompany($company)
            ->whereIn('employee_id', $scope->requireEmployeeIds($request->user(), $company, 'leave.requests.view'))
            ->with(['leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover'])
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('created_at')
            ->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return LeaveRequestResource::collection($requests)->response();
    }

    public function store(
        StoreLeaveRequestRequest $request,
        int $company,
        SubmitLeaveRequestAction $action,
        LeaveScopeResolver $scope,
    ): JsonResponse {
        $this->authorize('create', LeaveRequest::class);

        $data = $request->validated();
        abort_unless(
            $scope->allowsEmployee($request->user(), $company, 'leave.requests.create', (int) $data['employee_id']),
            403,
        );

        try {
            $leaveRequest = $action->execute(
                companyId: $company,
                employeeId: $data['employee_id'],
                leaveTypeId: $data['leave_type_id'],
                startDate: Carbon::parse($data['start_date']),
                endDate: Carbon::parse($data['end_date']),
                halfDayStart: $data['half_day_start'] ?? false,
                halfDayEnd: $data['half_day_end'] ?? false,
                reason: $data['reason'] ?? null,
                attachmentPath: null,
                submittedByUserId: $request->user()->id,
                attachmentId: isset($data['attachment_id']) ? (int) $data['attachment_id'] : null,
                requestUnit: $data['request_unit'] ?? 'days',
                startTime: $data['start_time'] ?? null,
                endTime: $data['end_time'] ?? null,
            );
        } catch (LeaveValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new LeaveRequestResource($leaveRequest->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response()->setStatusCode(201);
    }

    public function show(int $company, int $leaveRequest): JsonResponse
    {
        $model = LeaveRequest::forCompany($company)->with([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])->findOrFail($leaveRequest);
        $this->authorize('view', $model);

        return (new LeaveRequestResource($model))->response();
    }

    public function approve(ApproveLeaveRequestRequest $request, int $company, int $leaveRequest, LeaveApprovalCoordinator $coordinator): JsonResponse
    {
        $this->assertCompanyMembership($request, $company);
        $model = LeaveRequest::forCompany($company)->findOrFail($leaveRequest);
        $this->authorize('approve', $model);

        try {
            $updated = $coordinator->approve($company, $leaveRequest, $request->user(), $request->integer('expected_step_order') ?: null);
        } catch (LeaveTransitionException $e) {
            return response()->json(['error' => 'invalid_leave_transition', 'message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            return $this->workflowError($e);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }

    public function reject(RejectLeaveRequestRequest $request, int $company, int $leaveRequest, LeaveApprovalCoordinator $coordinator): JsonResponse
    {
        $this->assertCompanyMembership($request, $company);
        $model = LeaveRequest::forCompany($company)->findOrFail($leaveRequest);
        $this->authorize('reject', $model);

        try {
            $updated = $coordinator->reject($company, $leaveRequest, $request->user(), $request->validated()['decision_reason'], $request->integer('expected_step_order') ?: null);
        } catch (LeaveTransitionException $e) {
            return response()->json(['error' => 'invalid_leave_transition', 'message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            return $this->workflowError($e);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }

    public function returnRequest(ReturnLeaveRequestRequest $request, int $company, int $leaveRequest, LeaveApprovalCoordinator $coordinator): JsonResponse
    {
        $this->assertCompanyMembership($request, $company);
        $model = LeaveRequest::forCompany($company)->findOrFail($leaveRequest);
        $this->authorize('return', $model);

        try {
            $updated = $coordinator->returnForEdit($company, $leaveRequest, $request->user(), $request->validated()['reason'], $request->integer('expected_step_order') ?: null);
        } catch (LeaveTransitionException $e) {
            return response()->json(['error' => 'invalid_leave_transition', 'message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            return $this->workflowError($e);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }

    public function resubmit(ResubmitLeaveRequestRequest $request, int $company, int $leaveRequest, LeaveApprovalCoordinator $coordinator): JsonResponse
    {
        $this->assertCompanyMembership($request, $company);
        $model = LeaveRequest::forCompany($company)->findOrFail($leaveRequest);
        $this->authorize('resubmit', $model);

        try {
            $updated = $coordinator->resubmit($company, $leaveRequest, $request->user(), $request->validated());
        } catch (LeaveTransitionException $e) {
            return response()->json(['error' => 'invalid_leave_transition', 'message' => $e->getMessage()], 409);
        } catch (LeaveValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return $this->workflowError($e);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }

    public function cancel(CancelLeaveRequestRequest $request, int $company, int $leaveRequest, LeaveApprovalCoordinator $coordinator): JsonResponse
    {
        $this->assertCompanyMembership($request, $company);
        $model = LeaveRequest::forCompany($company)->findOrFail($leaveRequest);
        $this->authorize('cancel', $model);

        try {
            $updated = $coordinator->cancel($company, $leaveRequest, $request->user(), $request->validated()['cancellation_reason'] ?? null);
        } catch (LeaveTransitionException $e) {
            return response()->json(['error' => 'invalid_leave_transition', 'message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            return $this->workflowError($e);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }

    private function assertCompanyMembership(Request $request, int $company): void
    {
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }

        if ($user->hasPermission('platform.identity.manage')) {
            return;
        }

        abort_unless((int) $user->company_id === $company, 403, 'You do not belong to this company.');
    }

    /**
     * Maps approval-engine refusals to explicit responses; anything else is rethrown untouched.
     */
    private function workflowError(\Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof UnauthorizedApproverException => response()->json(['error' => 'not_the_assigned_approver', 'message' => $e->getMessage()], 403),
            $e instanceof ApproverNotResolvedException => response()->json(['error' => 'approver_not_resolved', 'message' => $e->getMessage()], 422),
            $e instanceof WorkflowRequiredException => response()->json(['error' => 'workflow_required', 'message' => $e->getMessage()], 409),
            $e instanceof WorkflowStepMismatchException,
            $e instanceof InvalidWorkflowTransitionException => response()->json(['error' => 'workflow_step_conflict', 'message' => $e->getMessage()], 409),
            default => throw $e,
        };
    }
}
