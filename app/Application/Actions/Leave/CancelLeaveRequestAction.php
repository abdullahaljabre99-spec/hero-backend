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
 * docs/WORKFLOWS.md §8: "Pending leave may be cancelled according to
 * permission. Approved leave requires formal cancellation." Both paths land
 * here; the distinction (permission to cancel pending vs. approved) is
 * enforced at the Policy layer (LeaveRequestPolicy::cancel), not here — this
 * action only performs the state-appropriate balance/attendance reversal
 * once authorization has already passed.
 *
 * - Cancelling a *pending* request: releases the reservation (never consumed).
 * - Cancelling an *approved* request: restores the consumed balance and
 *   reverses the attendance effect (WORKFLOWS.md §8: "remove leave effect
 *   from attendance").
 */
class CancelLeaveRequestAction
{
    public function __construct(
        private readonly LeaveBalanceService $balanceService,
        private readonly LeaveAttendanceIntegrationService $attendanceIntegration,
    ) {}

    /**
     * @throws LeaveTransitionException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $leaveRequestId, int $cancelledByUserId, ?string $cancellationReason): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $cancelledByUserId, $cancellationReason) {
            /** @var LeaveRequest $request */
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            $current = $request->status instanceof LeaveRequestStatus ? $request->status : LeaveRequestStatus::from($request->status);

            if (! $current->canTransitionTo(LeaveRequestStatus::Cancelled)) {
                throw new LeaveTransitionException($current, LeaveRequestStatus::Cancelled);
            }

            $leaveType = $request->leaveType;
            $wasApproved = $current === LeaveRequestStatus::Approved;

            if ($leaveType->deducts_balance) {
                $periodYear = (int) $request->start_date->year;
                $account = $this->balanceService->findOrCreateAccount($companyId, $request->employee_id, $leaveType->id, $periodYear);

                if ($wasApproved) {
                    $this->balanceService->restoreConsumed($account, (float) $request->number_of_days, $request);
                } else {
                    $this->balanceService->releaseReservation($account, (float) $request->number_of_days, $request);
                }
            }

            $request->forceFill([
                'status' => LeaveRequestStatus::Cancelled,
                'cancelled_by_user_id' => $cancelledByUserId,
                'cancelled_at' => now(),
                'cancellation_reason' => $cancellationReason,
            ])->save();

            if ($wasApproved && $leaveType->affects_attendance) {
                $this->attendanceIntegration->reverseLeaveEffect($request, $cancelledByUserId);
            }

            return $request->fresh();
        });
    }
}
