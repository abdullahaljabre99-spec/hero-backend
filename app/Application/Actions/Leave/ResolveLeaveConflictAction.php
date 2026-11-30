<?php

namespace App\Application\Actions\Leave;

use App\Domain\Leave\Models\LeaveConflict;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * docs/WORKFLOWS.md §29 "Conflict policy": no hidden resolution; require
 * explicit resolution; audit the result. This action only records the
 * decision — it never itself edits the punch or the leave request; whatever
 * correction is needed happens through the module that owns that record
 * (Attendance correction flow, or Leave cancellation), driven by a human
 * decision, not automatically here.
 */
class ResolveLeaveConflictAction
{
    /**
     * @throws ModelNotFoundException
     */
    public function execute(int $companyId, int $conflictId, int $resolvedByUserId, string $resolutionNote): LeaveConflict
    {
        /** @var LeaveConflict $conflict */
        $conflict = LeaveConflict::forCompany($companyId)->findOrFail($conflictId);

        $conflict->forceFill([
            'status' => 'resolved',
            'resolution_note' => $resolutionNote,
            'resolved_by_user_id' => $resolvedByUserId,
            'resolved_at' => now(),
        ])->save();

        return $conflict->fresh();
    }
}
