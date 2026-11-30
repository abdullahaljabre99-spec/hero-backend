<?php

namespace App\Application\Actions\Overtime;

use App\Application\Services\Overtime\OvertimeActionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use App\Domain\Overtime\Exceptions\OvertimeTransitionException;
use App\Domain\Overtime\Models\OvertimeAssignment;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class CancelOvertimeAssignmentAction
{
    public function __construct(private readonly OvertimeActionAccess $actionAccess) {}

    /**
     * @throws OvertimeTransitionException
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $assignmentId, User $actor, ?string $cancellationReason): OvertimeAssignment
    {
        return DB::transaction(function () use ($companyId, $assignmentId, $actor, $cancellationReason) {
            /** @var OvertimeAssignment $assignment */
            $assignment = OvertimeAssignment::forCompany($companyId)->lockForUpdate()->findOrFail($assignmentId);
            $this->actionAccess->authorizeEmployee($actor, $companyId, (int) $assignment->employee_id, 'overtime.assignments.cancel');

            $current = $assignment->status instanceof OvertimeAssignmentStatus
                ? $assignment->status
                : OvertimeAssignmentStatus::from($assignment->status);

            if (! $current->canTransitionTo(OvertimeAssignmentStatus::Cancelled)) {
                throw new OvertimeTransitionException($current->value, OvertimeAssignmentStatus::Cancelled->value, 'overtime assignment');
            }

            $assignment->forceFill([
                'status' => OvertimeAssignmentStatus::Cancelled,
                'cancelled_by_user_id' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $cancellationReason,
            ])->save();

            return $assignment->fresh();
        });
    }
}
