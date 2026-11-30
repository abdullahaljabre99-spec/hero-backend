<?php

namespace App\Domain\Termination\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationCaseEvent;
use App\Events\TerminationLifecycleEvent;

/**
 * Single writer of the append-only termination history and of the
 * channel-agnostic domain events. Call inside the business transaction so
 * the history row commits (or rolls back) together with the change it
 * describes.
 */
class TerminationHistory
{
    public function record(
        TerminationCase $case,
        string $eventType,
        ?int $actorUserId,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        ?string $reason = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
    ): TerminationCaseEvent {
        return TerminationCaseEvent::withoutGlobalScopes()->create([
            'company_id' => $case->company_id,
            'termination_case_id' => $case->id,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_user_id' => $actorUserId,
            'reason' => $reason,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ]);
    }

    /**
     * Manager change during the workflow: earlier history is never rewritten;
     * the change is appended and the case snapshot moves to the current
     * manager so the next step resolves against the current organisation.
     */
    public function syncManager(TerminationCase $case, ?int $actorUserId): void
    {
        $currentManagerId = Employee::withoutGlobalScopes()
            ->where('company_id', $case->company_id)
            ->whereKey($case->employee_id)
            ->value('manager_id');

        if ($currentManagerId === null || (int) $currentManagerId === (int) $case->manager_employee_id) {
            return;
        }

        TerminationCaseEvent::withoutGlobalScopes()->create([
            'company_id' => $case->company_id,
            'termination_case_id' => $case->id,
            'event_type' => 'manager_changed',
            'actor_user_id' => $actorUserId,
            'previous_manager_employee_id' => $case->manager_employee_id,
            'new_manager_employee_id' => (int) $currentManagerId,
            'reason' => 'The employee\'s manager changed while the termination was in progress; subsequent steps resolve against the new manager.',
        ]);

        $case->forceFill(['manager_employee_id' => (int) $currentManagerId])->save();
    }

    public function notify(string $type, TerminationCase $case, ?int $settlementId = null, ?int $actorUserId = null): void
    {
        TerminationLifecycleEvent::dispatch($type, $case->company_id, $case->id, $settlementId, $actorUserId);
    }
}
