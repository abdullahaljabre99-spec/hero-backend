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
 * docs/WORKFLOWS.md §11 "HR review" action "reject". `decision_reason` is
 * required at the HTTP validation layer (RejectOvertimeAssignmentRequest),
 * mirroring the identical Leave precedent (docs/CLAUDE.md §57).
 */
class RejectOvertimeAssignmentAction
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
                'overtime.assignments.reject',
                excludeOwnEmployee: true,
            );

            $current = $assignment->status instanceof OvertimeAssignmentStatus
                ? $assignment->status
                : OvertimeAssignmentStatus::from($assignment->status);

            if (! $current->canTransitionTo(OvertimeAssignmentStatus::Rejected)) {
                throw new OvertimeTransitionException($current->value, OvertimeAssignmentStatus::Rejected->value, 'overtime assignment');
            }

            $assignment->forceFill([
                'status' => OvertimeAssignmentStatus::Rejected,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
                'decision_reason' => $decisionReason,
            ])->save();

            return $assignment->fresh();
        });
    }
}
