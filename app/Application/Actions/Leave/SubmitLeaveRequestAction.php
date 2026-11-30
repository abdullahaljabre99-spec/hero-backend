<?php

namespace App\Application\Actions\Leave;

use App\Application\Services\Attachment\RequestAttachmentService;
use App\Application\Services\Workflow\RequestWorkflowGate;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Leave\Services\LeaveEligibilityService;
use App\Domain\Workflow\Exceptions\InvalidWorkflowDefinitionException;
use App\Domain\Workflow\Exceptions\NoMatchingConditionSetException;
use App\Domain\Workflow\Exceptions\WorkflowRequiredException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §8 default documented path:
 * Employee -> Direct Manager -> HR -> Final Approval -> Update Leave Balance
 * -> Update Attendance -> Send Payroll Impact -> Notify Employee.
 *
 * This action covers submission only: validate, compute days, reserve
 * balance, create the request in `pending` status. Balance is *reserved*
 * (not yet consumed) here — consumption happens on approval
 * (ApproveLeaveRequestAction), matching docs/WORKFLOWS.md's distinction
 * between a pending request (§8 cancellable) and a consumed one.
 */
class SubmitLeaveRequestAction
{
    public function __construct(
        private readonly LeaveEligibilityService $eligibilityService,
        private readonly LeaveBalanceService $balanceService,
        private readonly RequestWorkflowGate $workflowGate,
        private readonly RequestAttachmentService $attachments,
    ) {}

    /**
     * @throws LeaveValidationException
     */
    public function execute(
        int $companyId,
        int $employeeId,
        int $leaveTypeId,
        Carbon $startDate,
        Carbon $endDate,
        bool $halfDayStart,
        bool $halfDayEnd,
        ?string $reason,
        ?string $attachmentPath,
        int $submittedByUserId,
        ?int $attachmentId = null,
        string $requestUnit = 'days',
        ?string $startTime = null,
        ?string $endTime = null,
    ): LeaveRequest {
        // F-11: $attachmentPath is LEGACY and deliberately ignored. A client-supplied string can never
        // satisfy an attachment requirement or be stored; only an uploaded attachment (by id) counts.
        try {
            $definition = $this->workflowGate->assertCanSubmit($companyId, 'leave_request');
        } catch (WorkflowRequiredException $e) {
            throw new LeaveValidationException($e->getMessage(), 'workflow_not_configured');
        }

        if ($definition === null) {
            // Unreachable while leave_request is in workflow_enforcement.always_required; kept so a
            // configuration change can never reintroduce a request without an approval path.
            throw new LeaveValidationException('No active approval workflow is configured for [leave_request].', 'workflow_not_configured');
        }

        // Everything that decides whether the request may be accepted happens INSIDE one transaction
        // while holding row locks (F-04), so two concurrent submissions can neither both pass the
        // availability check nor both reserve the same days:
        //   1. lock the employee row  -> serializes all submissions of one employee (also covers the
        //      overlap check across different leave types);
        //   2. lock the balance account row -> availability is read from the locked, current row;
        //   3. reserve through the ledger (which re-locks, idempotently) and start the workflow.
        // Any failure (validation, workflow start, constraint) rolls the whole thing back, including
        // the reservation. Lock order is always employee -> account, so it cannot deadlock itself.
        try {
            return DB::transaction(function () use (
                $companyId, $employeeId, $leaveTypeId, $startDate, $endDate, $halfDayStart, $halfDayEnd,
                $reason, $submittedByUserId, $attachmentId, $definition, $requestUnit, $startTime, $endTime,
            ) {
                Employee::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($employeeId);

                $submitter = User::query()->findOrFail($submittedByUserId);
                $attachment = $this->attachments->claimable($attachmentId, $submitter, $companyId);
                if ($attachmentId !== null && $attachment === null) {
                    throw LeaveValidationException::invalidAttachment();
                }

                $leaveType = LeaveType::forCompany($companyId)->findOrFail($leaveTypeId);
                if ($requestUnit === 'hours') {
                    if ($startDate->toDateString() !== $endDate->toDateString()
                        || $startTime === null || $endTime === null || $endTime <= $startTime) {
                        throw LeaveValidationException::invalidHourlyPeriod();
                    }
                    $durationHours = Carbon::createFromFormat('H:i', $startTime)
                        ->diffInMinutes(Carbon::createFromFormat('H:i', $endTime)) / 60;
                    $numberOfDays = round($durationHours / (float) $leaveType->hours_per_day, 2);
                } else {
                    $durationHours = null;
                    $numberOfDays = $this->eligibilityService->computeNumberOfDays(
                        $companyId, $employeeId, $startDate, $endDate, $halfDayStart, $halfDayEnd,
                    );
                }

                $periodYear = (int) $startDate->year;
                $account = $this->balanceService->findOrCreateAccount($companyId, $employeeId, $leaveType->id, $periodYear);
                $account = $this->balanceService->lockAccount($account->id);
                $availableBefore = $this->balanceService->availableBalance($account);

                $this->eligibilityService->assertEligible(
                    companyId: $companyId,
                    employeeId: $employeeId,
                    leaveType: $leaveType,
                    startDate: $startDate,
                    endDate: $endDate,
                    halfDayStart: $halfDayStart,
                    halfDayEnd: $halfDayEnd,
                    attachmentPath: $attachment?->uuid, // non-null ONLY for a verified, claimable upload
                    availableBalance: $availableBefore,
                    numberOfDays: $numberOfDays,
                    requestUnit: $requestUnit,
                    startTime: $startTime,
                    endTime: $endTime,
                );

                $request = LeaveRequest::create([
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'leave_type_id' => $leaveType->id,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'half_day_start' => $halfDayStart,
                    'half_day_end' => $halfDayEnd,
                    'request_unit' => $requestUnit,
                    'start_time' => $requestUnit === 'hours' ? $startTime : null,
                    'end_time' => $requestUnit === 'hours' ? $endTime : null,
                    'duration_hours' => $durationHours,
                    'number_of_days' => $numberOfDays,
                    'balance_before' => $availableBefore,
                    'balance_after_projected' => $leaveType->deducts_balance ? round($availableBefore - $numberOfDays, 2) : $availableBefore,
                    'reason' => $reason,
                    'attachment_path' => null,
                    'status' => 'pending',
                    'submitted_by_user_id' => $submittedByUserId,
                    'submitted_at' => now(),
                ]);

                if ($leaveType->deducts_balance) {
                    $this->balanceService->reserve($account, $numberOfDays, $request);
                }

                if ($attachment !== null) {
                    $this->attachments->claim($attachment, $request);
                }

                $instance = $this->workflowGate->start(
                    $definition,
                    $request,
                    $submitter,
                    [
                        'employee_is_requester' => $submitter->company_id !== null
                            && (int) $submitter->company_id === $companyId
                            && $submitter->employee_id !== null
                            && (int) $submitter->employee_id === $employeeId,
                        'requester_user_id' => (int) $submitter->id,
                    ],
                );
                $request->forceFill(['workflow_instance_id' => $instance->id])->save();

                return $request->fresh();
            });
        } catch (NoMatchingConditionSetException|InvalidWorkflowDefinitionException $e) {
            // Rolled back above; report as a configuration problem, never an unhandled 500.
            throw new LeaveValidationException($e->getMessage(), 'workflow_not_configured');
        }
    }
}
