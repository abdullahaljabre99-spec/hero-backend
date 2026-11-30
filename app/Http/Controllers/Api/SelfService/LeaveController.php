<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Actions\Leave\LeaveApprovalCoordinator;
use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\CancelOwnLeaveRequest;
use App\Http\Requests\SelfService\StoreOwnLeaveRequest;
use App\Http\Resources\LeaveBalanceAccountResource;
use App\Http\Resources\LeaveRequestResource;
use App\Http\Resources\LeaveTypeResource;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveController extends Controller
{
    use ResolvesSelfService;

    public function types(): JsonResponse
    {
        $types = LeaveType::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->where('status', 'active')->orderBy('name')->get();

        return LeaveTypeResource::collection($types)->response();
    }

    public function balances(Request $request, OwnRecordQuery $own): JsonResponse
    {
        $rows = $own->for(LeaveBalanceAccount::class, $this->ctx())
            ->with(['leaveType', 'employee'])
            ->when($request->filled('period_year'), fn ($q) => $q->where('period_year', $request->integer('period_year')))
            ->orderByDesc('period_year')->get();

        return LeaveBalanceAccountResource::collection($rows)->response();
    }

    public function index(Request $request, OwnRecordQuery $own): JsonResponse
    {
        $rows = $own->for(LeaveRequest::class, $this->ctx())->with([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('id')->paginate($this->perPage());

        return LeaveRequestResource::collection($rows)->response();
    }

    public function show(int $leaveRequest, OwnRecordQuery $own): JsonResponse
    {
        return (new LeaveRequestResource($own->for(LeaveRequest::class, $this->ctx())->with([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])->findOrFail($leaveRequest)))->response();
    }

    /** The employee is ALWAYS the authenticated user's own employee; no employee_id is accepted. */
    public function store(StoreOwnLeaveRequest $request, SubmitLeaveRequestAction $action): JsonResponse
    {
        $data = $request->validated();

        try {
            $leave = $action->execute(
                companyId: $this->ctx()->companyId,
                employeeId: $this->ctx()->employeeId(),
                leaveTypeId: (int) $data['leave_type_id'],
                startDate: Carbon::parse($data['start_date']),
                endDate: Carbon::parse($data['end_date']),
                halfDayStart: (bool) ($data['half_day_start'] ?? false),
                halfDayEnd: (bool) ($data['half_day_end'] ?? false),
                reason: $data['reason'] ?? null,
                attachmentPath: null,
                submittedByUserId: $this->ctx()->userId,
                attachmentId: isset($data['attachment_id']) ? (int) $data['attachment_id'] : null,
                requestUnit: $data['request_unit'] ?? 'days',
                startTime: $data['start_time'] ?? null,
                endTime: $data['end_time'] ?? null,
            );
        } catch (LeaveValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new LeaveRequestResource($leave->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response()->setStatusCode(201);
    }

    public function cancel(
        CancelOwnLeaveRequest $request,
        int $leaveRequest,
        OwnRecordQuery $own,
        LeaveApprovalCoordinator $coordinator,
    ): JsonResponse
    {
        $own->for(LeaveRequest::class, $this->ctx())->findOrFail($leaveRequest);

        try {
            $updated = $coordinator->cancel(
                $this->ctx()->companyId,
                $leaveRequest,
                $request->user(),
                $request->validated()['cancellation_reason'] ?? null,
            );
        } catch (LeaveTransitionException $e) {
            return response()->json(['error' => 'invalid_leave_transition', 'message' => $e->getMessage()], 409);
        }

        return (new LeaveRequestResource($updated->load([
            'leaveType', 'employee.branch', 'employee.department', 'workflowInstance.steps.resolvedApprover',
        ])))->response();
    }
}
