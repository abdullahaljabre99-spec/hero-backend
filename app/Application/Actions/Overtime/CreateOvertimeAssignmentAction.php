<?php

namespace App\Application\Actions\Overtime;

use App\Application\Services\Overtime\OvertimeActionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use App\Domain\Overtime\Exceptions\OvertimeValidationException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Services\OvertimeEligibilityService;
use App\Domain\Overtime\Services\OvertimeLeaveConflictService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §11 main flow step 1: "Manager Creates Assignment".
 * By default this also submits the assignment for HR review in the same
 * call (status `pending_hr`) — mirroring
 * App\Application\Actions\Leave\SubmitLeaveRequestAction's create+submit
 * combination — since the documented flow has no separate manager
 * "save draft" step as its main path. Passing submit:false creates a
 * `draft` row instead, for the documented `draft` state
 * (docs/WORKFLOWS.md §11 "Overtime states").
 */
class CreateOvertimeAssignmentAction
{
    public function __construct(
        private readonly OvertimeEligibilityService $eligibilityService,
        private readonly OvertimeLeaveConflictService $conflictService,
        private readonly OvertimeActionAccess $actionAccess,
    ) {}

    /**
     * @throws OvertimeValidationException
     */
    public function execute(
        int $companyId,
        int $employeeId,
        Carbon $date,
        string $startTime,
        string $endTime,
        ?string $task,
        ?string $reason,
        ?string $notes,
        ?string $attachmentPath,
        User $actor,
        bool $submit = true,
    ): OvertimeAssignment {
        return DB::transaction(function () use (
            $companyId, $employeeId, $date, $startTime, $endTime, $task, $reason,
            $notes, $attachmentPath, $actor, $submit,
        ) {
            $this->actionAccess->authorizeEmployee($actor, $companyId, $employeeId, 'overtime.assignments.create');
            $this->eligibilityService->assertEligible($companyId, $employeeId, $date, $startTime, $endTime);
            $expectedMinutes = $this->eligibilityService->expectedMinutes($date, $startTime, $endTime);

            $assignment = OvertimeAssignment::create([
                'company_id' => $companyId,
                'employee_id' => $employeeId,
                'date' => $date->toDateString(),
                'task' => $task,
                'reason' => $reason,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'expected_minutes' => $expectedMinutes,
                'notes' => $notes,
                'attachment_path' => $attachmentPath,
                'status' => $submit ? OvertimeAssignmentStatus::PendingHr : OvertimeAssignmentStatus::Draft,
                'assigned_by_user_id' => $actor->id,
                'submitted_at' => $submit ? now() : null,
            ]);

            // docs/CLAUDE.md §17: record (never block) the warning at
            // creation time so HR sees it during review — approval is
            // where this is actually enforced (ApproveOvertimeAssignmentAction).
            $this->conflictService->detectAndRecord($assignment);

            return $assignment->fresh();
        });
    }
}
