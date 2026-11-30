<?php

namespace App\Application\Actions\Leave;

use App\Application\Services\Workflow\RequestWorkflowGate;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Enums\LeaveRequestStatus;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Leave\Services\LeaveEligibilityService;
use App\Domain\Workflow\Exceptions\WorkflowRequiredException;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Decides a leave request through the approval matrix. The business effect (balance consumption,
 * attendance update) runs ONLY when the engine reports the whole chain approved, in the same
 * transaction as the final engine decision, so a failure in either rolls both back.
 */
class LeaveApprovalCoordinator
{
    public const OPERATION = 'leave_request';

    public function __construct(
        private readonly RequestWorkflowGate $gate,
        private readonly WorkflowTransitionService $transitions,
        private readonly ApproveLeaveRequestAction $approve,
        private readonly RejectLeaveRequestAction $reject,
        private readonly CancelLeaveRequestAction $cancel,
    ) {}

    public function approve(int $companyId, int $leaveRequestId, User $actor, ?int $expectedStepOrder = null): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $actor, $expectedStepOrder) {
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            if ($this->gate->mode($companyId, self::OPERATION, $request->workflow_instance_id) === RequestWorkflowGate::MODE_WORKFLOW) {
                $instance = WorkflowInstance::query()->findOrFail($request->workflow_instance_id);
                if ($instance->currentStep()?->resolution_status !== null && $instance->currentStep()->resolution_status->value !== 'resolved') {
                    $instance = $this->transitions->retryResolution($instance);
                }
                $instance = $this->transitions->approve($instance, $actor, $expectedStepOrder ?? (int) $instance->current_step_order);

                if ($instance->status->value !== 'approved') {
                    return $request->fresh(); // advanced to the next approver; no business effect yet
                }
            }

            return $this->approve->execute($companyId, $leaveRequestId, $actor->id);
        });
    }

    public function reject(int $companyId, int $leaveRequestId, User $actor, string $reason, ?int $expectedStepOrder = null): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $actor, $reason, $expectedStepOrder) {
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            if ($this->gate->mode($companyId, self::OPERATION, $request->workflow_instance_id) === RequestWorkflowGate::MODE_WORKFLOW) {
                $instance = WorkflowInstance::query()->findOrFail($request->workflow_instance_id);
                if ($instance->currentStep()?->resolution_status !== null && $instance->currentStep()->resolution_status->value !== 'resolved') {
                    $instance = $this->transitions->retryResolution($instance);
                }
                $this->transitions->reject($instance, $actor, $expectedStepOrder ?? (int) $instance->current_step_order, $reason);
            }

            return $this->reject->execute($companyId, $leaveRequestId, $actor->id, $reason);
        });
    }

    public function cancel(int $companyId, int $leaveRequestId, User $actor, ?string $reason): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $actor, $reason) {
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            if ($request->workflow_instance_id !== null) {
                $instance = WorkflowInstance::query()->find($request->workflow_instance_id);
                if ($instance !== null && ! $instance->status->isTerminal()) {
                    $this->transitions->cancel($instance, $actor, $reason ?: 'Cancelled together with the leave request', ['leave.requests.cancel']);
                }
            }

            return $this->cancel->execute($companyId, $leaveRequestId, $actor->id, $reason);
        });
    }

    /**
     * Sends a pending leave request back to its requester (F-08). The resolved approver of the current
     * step returns the Workflow instance and, in the same transaction, the leave request moves to
     * `returned`. The reserved balance is kept (the request is still a live claim on those days and
     * still counts for overlap checks); history keeps the returning actor and reason.
     */
    public function returnForEdit(int $companyId, int $leaveRequestId, User $actor, string $reason, ?int $expectedStepOrder = null): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $actor, $reason, $expectedStepOrder) {
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            if (! $request->status->canTransitionTo(LeaveRequestStatus::Returned)) {
                throw new LeaveTransitionException($request->status, LeaveRequestStatus::Returned);
            }

            if ($this->gate->mode($companyId, self::OPERATION, $request->workflow_instance_id) !== RequestWorkflowGate::MODE_WORKFLOW) {
                throw new WorkflowRequiredException('This leave request has no workflow instance, so it cannot be returned.');
            }

            $instance = WorkflowInstance::query()->findOrFail($request->workflow_instance_id);
            $this->transitions->return($instance, $actor, $expectedStepOrder ?? (int) $instance->current_step_order, $reason);

            $request->forceFill(['status' => LeaveRequestStatus::Returned, 'decision_reason' => $reason])->save();

            return $request->fresh();
        });
    }

    /**
     * Requester edit + resubmission of a RETURNED leave request, atomically. Editable fields are
     * limited to what cannot invalidate the reservation: the reason, and the dates/half-day flags as
     * long as the working-day count and the balance period stay the same (then the existing
     * reservation still describes the request exactly). Anything that changes the day count must be a
     * cancellation plus a new request — an owner decision is documented in HERO_API_HARDENING_REPORT.md.
     * Eligibility (overlap, notice, active employee) is re-checked against the corrected values.
     *
     * @param  array{start_date?: string, end_date?: string, half_day_start?: bool, half_day_end?: bool, reason?: ?string}  $changes
     */
    public function resubmit(int $companyId, int $leaveRequestId, User $actor, array $changes = []): LeaveRequest
    {
        return DB::transaction(function () use ($companyId, $leaveRequestId, $actor, $changes) {
            $request = LeaveRequest::forCompany($companyId)->lockForUpdate()->findOrFail($leaveRequestId);

            if ($request->status !== LeaveRequestStatus::Returned) {
                throw new LeaveTransitionException($request->status, LeaveRequestStatus::Pending);
            }

            $start = Carbon::parse($changes['start_date'] ?? $request->start_date);
            $end = Carbon::parse($changes['end_date'] ?? $request->end_date);
            $halfStart = (bool) ($changes['half_day_start'] ?? $request->half_day_start);
            $halfEnd = (bool) ($changes['half_day_end'] ?? $request->half_day_end);

            $eligibility = app(LeaveEligibilityService::class);
            $requestUnit = $request->request_unit ?? 'days';
            $startTime = $request->start_time;
            $endTime = $request->end_time;
            $days = $requestUnit === 'hours'
                ? round(Carbon::parse($startTime)->diffInMinutes(Carbon::parse($endTime)) / 60 / (float) $request->leaveType->hours_per_day, 2)
                : $eligibility->computeNumberOfDays($companyId, (int) $request->employee_id, $start, $end, $halfStart, $halfEnd);

            if (abs($days - (float) $request->number_of_days) > 0.001 || (int) $start->year !== (int) Carbon::parse($request->start_date)->year) {
                throw LeaveValidationException::resubmitChangesBalance();
            }

            // The reservation is already held, so the request's own days are added back to what the
            // account reports as available; they are not charged twice.
            $balances = app(LeaveBalanceService::class);
            $account = $balances->findOrCreateAccount($companyId, (int) $request->employee_id, (int) $request->leave_type_id, (int) Carbon::parse($request->start_date)->year);
            $available = $request->leaveType->deducts_balance
                ? $balances->availableBalance($account) + (float) $request->number_of_days
                : (float) $request->balance_before;

            $eligibility->assertEligible(
                companyId: $companyId, employeeId: (int) $request->employee_id, leaveType: $request->leaveType,
                startDate: $start, endDate: $end, halfDayStart: $halfStart, halfDayEnd: $halfEnd,
                attachmentPath: $request->attachment_path,
                // the reservation is already held, so the days being re-validated are not charged twice
                availableBalance: $available,
                numberOfDays: $days, requestUnit: $requestUnit, startTime: $startTime, endTime: $endTime,
                excludeLeaveRequestId: $request->id,
            );

            $instance = WorkflowInstance::query()->findOrFail($request->workflow_instance_id);
            $this->transitions->resubmit($instance, $actor, null, ['leave.requests.resubmit']);

            $request->forceFill([
                'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(),
                'half_day_start' => $halfStart, 'half_day_end' => $halfEnd,
                'reason' => array_key_exists('reason', $changes) ? $changes['reason'] : $request->reason,
                'status' => LeaveRequestStatus::Pending, 'decision_reason' => null,
            ])->save();

            return $request->fresh();
        });
    }
}
