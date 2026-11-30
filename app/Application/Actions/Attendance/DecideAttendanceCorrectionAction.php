<?php

namespace App\Application\Actions\Attendance;

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use RuntimeException;

/**
 * Approve or reject a submitted correction. Deliberately does NOT apply
 * the correction's effect — approval and application are two distinct
 * semantic actions (docs/CLAUDE.md §43: "Approve != Execute"). See
 * ApplyAttendanceCorrectionAction below for the effect-applying step.
 */
class DecideAttendanceCorrectionAction
{
    public function approve(AttendanceCorrectionRequest $correction, int $decidedByUserId, ?string $reason = null): AttendanceCorrectionRequest
    {
        $this->assertDecidable($correction);

        $correction->update([
            'status' => AttendanceCorrectionRequest::STATUS_APPROVED,
            'decided_by_user_id' => $decidedByUserId,
            'decided_at' => now(),
            'decision_reason' => $reason,
        ]);

        return $correction->fresh();
    }

    public function reject(AttendanceCorrectionRequest $correction, int $decidedByUserId, string $reason): AttendanceCorrectionRequest
    {
        $this->assertDecidable($correction);

        $correction->update([
            'status' => AttendanceCorrectionRequest::STATUS_REJECTED,
            'decided_by_user_id' => $decidedByUserId,
            'decided_at' => now(),
            'decision_reason' => $reason,
        ]);

        return $correction->fresh();
    }

    private function assertDecidable(AttendanceCorrectionRequest $correction): void
    {
        if ($correction->status !== AttendanceCorrectionRequest::STATUS_SUBMITTED) {
            throw new RuntimeException("Correction request #{$correction->id} is not in a decidable state (current status: {$correction->status}).");
        }
    }
}
