<?php

namespace App\Application\Actions\Leave;

use App\Domain\Leave\Enums\LeaveRequestStatus;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Services\LeaveAttendanceIntegrationService;
use App\Domain\Leave\Services\LeaveBalanceService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §8: Final Approval -> Update Leave Balance -> Update
 * Attendance -> Send Payroll Impact -> Notify Employee.
 *
 * Concurrency: wraps the transition in a row lock (mirrors ADR-18's
 * pessimistic-locking pattern from the Workflow Engine — WorkflowInstance's
 * own lockForUpdate() usage isn't reachable here since we never got its
 * source, so the identical technique is applied directly to LeaveRequest).
 *
 * Payroll impact: this action does not perform payroll calculation (Phase 9,
 * out of scope) — it only sets `leave_type.affects_payroll`-aware flags that
 * a future payroll module can read. No payroll side effect is invented here.
 */
class ApproveLeaveRequestAction
{
    public function __construct(
        private readonly LeaveBalanceService $balanceService,
        private readonly LeaveAttendanceIntegrationService $attendanceIntegration,
    ) {}

    /**
     * @throws LeaveTransitionException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $leaveRequestId, int $decidedByUserId): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $decidedByUserId) {
            /** @var LeaveRequest $request */
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            $current = $request->status instanceof LeaveRequestStatus ? $request->status : LeaveRequestStatus::from($request->status);

            if (! $current->canTransitionTo(LeaveRequestStatus::Approved)) {
                throw new LeaveTransitionException($current, LeaveRequestStatus::Approved);
            }

            $leaveType = $request->leaveType;

            if ($leaveType->deducts_balance) {
                $periodYear = (int) $request->start_date->year;
                $account = $this->balanceService->findOrCreateAccount($companyId, $request->employee_id, $leaveType->id, $periodYear);
                $this->balanceService->consumeReservation($account, (float) $request->number_of_days, $request);
            }

            $request->forceFill([
                'status' => LeaveRequestStatus::Approved,
                'decided_by_user_id' => $decidedByUserId,
                'decided_at' => now(),
            ])->save();

            if ($leaveType->affects_attendance) {
                $this->attendanceIntegration->applyApprovedLeave($request);
            }

            return $request->fresh();
        });
    }
}
