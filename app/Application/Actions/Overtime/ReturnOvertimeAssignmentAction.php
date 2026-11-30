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
 * docs/WORKFLOWS.md §11 "HR review" action "return to manager" — a
 * distinct documented HR action for Overtime (unlike Leave, which has no
 * "returned" state). The assignment goes back to `returned`; the manager
 * edits and resubmits via SubmitOvertimeAssignmentAction.
 */
class ReturnOvertimeAssignmentAction
{
    public function __construct(private readonly OvertimeActionAccess $actionAccess) {}

    /**
     * @throws OvertimeTransitionException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $assignmentId, User $actor, string $decisionReason): OvertimeAssignment
    {
        return DB::transaction(function () use ($companyId, $assignmentId, $actor, $decisionReason) {
            /** @var OvertimeAssignment $assignment */
            $assignment = OvertimeAssignment::forCompany($companyId)->lockForUpdate()->findOrFail($assignmentId);
            $this->actionAccess->authorizeEmployee(
                $actor,
                $companyId,
                (int) $assignment->employee_id,
                'overtime.assignments.return',
                excludeOwnEmployee: true,
            );

            $current = $assignment->status instanceof OvertimeAssignmentStatus
                ? $assignment->status
                : OvertimeAssignmentStatus::from($assignment->status);

            if (! $current->canTransitionTo(OvertimeAssignmentStatus::Returned)) {
                throw new OvertimeTransitionException($current->value, OvertimeAssignmentStatus::Returned->value, 'overtime assignment');
            }

            $assignment->forceFill([
                'status' => OvertimeAssignmentStatus::Returned,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
                'decision_reason' => $decisionReason,
            ])->save();

            return $assignment->fresh();
        });
    }
}
