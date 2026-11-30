<?php

namespace App\Application\Actions\Overtime;

use App\Application\Services\Overtime\OvertimeActionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Exceptions\OvertimeValidationException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Services\OvertimeLeaveConflictService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §11 "HR review" action "approve".
 *
 * docs/CLAUDE.md §17 / docs/MODULES.md §16: an overtime assignment that
 * conflicts with an employee's approved leave on the same date "must not
 * be automatically approved" — enforced here as a hard block until the
 * conflict is explicitly resolved via the existing LeaveConflict endpoint.
 *
 * Conflict detection and recording use a separate committed transaction so
 * the warning remains available when approval is blocked.
 */
class ApproveOvertimeAssignmentAction
{
    public function __construct(
        private readonly OvertimeLeaveConflictService $conflictService,
        private readonly OvertimeActionAccess $actionAccess,
    ) {}

    /**
     * @throws OvertimeTransitionException
     * @throws OvertimeValidationException
     * @throws ModelNotFoundException
     */
    public function execute(
        int $companyId,
        int $assignmentId,
        User $actor
    ): OvertimeAssignment {
        $hasConflict = DB::transaction(function () use ($companyId, $assignmentId, $actor) {
            /** @var OvertimeAssignment $assignment */
            $assignment = OvertimeAssignment::forCompany($companyId)
                ->lockForUpdate()
                ->findOrFail($assignmentId);

            $this->actionAccess->authorizeEmployee(
                $actor,
                $companyId,
                (int) $assignment->employee_id,
                'overtime.assignments.approve',
                excludeOwnEmployee: true,
            );

            $current = $assignment->status instanceof OvertimeAssignmentStatus
                ? $assignment->status
                : OvertimeAssignmentStatus::from($assignment->status);

            if (! $current->canTransitionTo(OvertimeAssignmentStatus::Approved)) {
                throw new OvertimeTransitionException(
                    $current->value,
                    OvertimeAssignmentStatus::Approved->value,
                    'overtime assignment'
                );
            }

            return $this->conflictService->detectAndRecord($assignment);
        });

        if ($hasConflict) {
            throw OvertimeValidationException::conflictsWithApprovedLeave();
        }

        /**
         * The actual status change is transactional.
         *
         * Re-lock the assignment and re-check its current state to protect
         * against concurrent changes after the initial read.
         */
        return DB::transaction(function () use (
            $companyId,
            $assignmentId,
            $actor
        ) {
            /** @var OvertimeAssignment $assignment */
            $assignment = OvertimeAssignment::forCompany($companyId)
                ->lockForUpdate()
                ->findOrFail($assignmentId);
            $this->actionAccess->authorizeEmployee(
                $actor,
                $companyId,
                (int) $assignment->employee_id,
                'overtime.assignments.approve',
                excludeOwnEmployee: true,
            );

            $current = $assignment->status instanceof OvertimeAssignmentStatus
                ? $assignment->status
                : OvertimeAssignmentStatus::from($assignment->status);

            if (! $current->canTransitionTo(OvertimeAssignmentStatus::Approved)) {
                throw new OvertimeTransitionException(
                    $current->value,
                    OvertimeAssignmentStatus::Approved->value,
                    'overtime assignment'
                );
            }

            /**
             * A conflict could have been recorded by another request between
             * the initial detection and this transaction. Never approve while
             * an open conflict exists.
             */
            if ($this->conflictService->hasOpenConflict($assignment)) {
                throw OvertimeValidationException::conflictsWithApprovedLeave();
            }

            $assignment->forceFill([
                'status' => OvertimeAssignmentStatus::Approved,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
            ])->save();

            return $assignment->fresh();
        });
    }
}
