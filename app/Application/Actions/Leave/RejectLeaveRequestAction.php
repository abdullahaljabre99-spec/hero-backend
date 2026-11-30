<?php

namespace App\Application\Actions\Leave;

use App\Domain\Leave\Enums\LeaveRequestStatus;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Services\LeaveBalanceService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §8: rejection does not consume balance and does not
 * touch attendance ("attendance is not marked as leave" on reject). Only the
 * earlier reservation (if any) is released.
 *
 * `decision_reason` is required at the HTTP validation layer
 * (DecideLeaveRequestRequest) per WORKFLOWS.md §28 "avoid generic messages
 * when the cause is known".
 */
class RejectLeaveRequestAction
{
    public function __construct(
        private readonly LeaveBalanceService $balanceService,
    ) {}

    /**
     * @throws LeaveTransitionException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $leaveRequestId, int $decidedByUserId, string $decisionReason): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $decidedByUserId, $decisionReason) {
            /** @var LeaveRequest $request */
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            $current = $request->status instanceof LeaveRequestStatus ? $request->status : LeaveRequestStatus::from($request->status);

            if (! $current->canTransitionTo(LeaveRequestStatus::Rejected)) {
                throw new LeaveTransitionException($current, LeaveRequestStatus::Rejected);
            }

            $leaveType = $request->leaveType;

            if ($leaveType->deducts_balance) {
                $periodYear = (int) $request->start_date->year;
                $account = $this->balanceService->findOrCreateAccount($companyId, $request->employee_id, $leaveType->id, $periodYear);
                $this->balanceService->releaseReservation($account, (float) $request->number_of_days, $request);
            }

            $request->forceFill([
                'status' => LeaveRequestStatus::Rejected,
                'decided_by_user_id' => $decidedByUserId,
                'decided_at' => now(),
                'decision_reason' => $decisionReason,
            ])->save();

            return $request->fresh();
        });
    }
}
