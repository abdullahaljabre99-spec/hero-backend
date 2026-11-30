<?php

namespace App\Application\Actions\Overtime;

use App\Application\Services\Overtime\OvertimeActionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Moves a `draft` or `returned` assignment into `pending_hr` — used for
 * the manager's initial submission of a saved draft, and for
 * resubmission after HR returns an assignment for edits
 * (docs/WORKFLOWS.md §11 HR action "return to manager").
 */
class SubmitOvertimeAssignmentAction
{
    public function __construct(private readonly OvertimeActionAccess $actionAccess) {}

    /**
     * @throws OvertimeTransitionException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $assignmentId, User $actor): OvertimeAssignment
    {
        return DB::transaction(function () use ($companyId, $assignmentId, $actor) {
            /** @var OvertimeAssignment $assignment */
            $assignment = OvertimeAssignment::forCompany($companyId)->lockForUpdate()->findOrFail($assignmentId);
            $this->actionAccess->authorizeEmployee($actor, $companyId, (int) $assignment->employee_id, 'overtime.assignments.submit');

            $current = $assignment->status instanceof OvertimeAssignmentStatus
                ? $assignment->status
                : OvertimeAssignmentStatus::from($assignment->status);

            if (! $current->canTransitionTo(OvertimeAssignmentStatus::PendingHr)) {
                throw new OvertimeTransitionException($current->value, OvertimeAssignmentStatus::PendingHr->value, 'overtime assignment');
            }

            $assignment->forceFill([
                'status' => OvertimeAssignmentStatus::PendingHr,
                'submitted_at' => now(),
            ])->save();

            return $assignment->fresh();
        });
    }
}
