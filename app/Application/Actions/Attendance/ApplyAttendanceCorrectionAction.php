<?php

namespace App\Application\Actions\Attendance;

use App\Application\Actions\Payroll\CreateRetroactiveAdjustmentFromAttendanceAction;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Applies an APPROVED correction's effect. "The correction must
 * reference the original data but never overwrite it" (docs/DATABASE.md
 * §16): for Add/Edit In/Out correction types, this creates a NEW
 * attendance_raw_movements row (source = "correction", referencing the
 * correction request in raw_payload for traceability) rather than ever
 * calling update() on an existing raw movement — and then triggers
 * CalculateDailyAttendanceAction so the day's result reflects it.
 *
 * "Delete Duplicate" is handled without ever deleting the raw row
 * either: the target movement's status is set to "ignored" (excluded
 * from future calculation passes) rather than removed, preserving it
 * for audit per docs/CLAUDE.md §12.
 *
 * "Edit Day Result" / "Correct Shift" types have no new-movement effect
 * of their own — they simply trigger a recalculation pass (Correct
 * Shift's actual reassignment goes through
 * App\Application\Actions\Shift\AssignScheduleAction, called separately
 * by the caller before this action, per the same
 * approve-then-execute-as-distinct-steps principle).
 */
class ApplyAttendanceCorrectionAction
{
    public function __construct(
        private readonly RecordRawMovementAction $recordRawMovementAction,
        private readonly CalculateDailyAttendanceAction $calculateDailyAttendanceAction,
        private readonly CreateRetroactiveAdjustmentFromAttendanceAction $retroactiveFromAttendance,
    ) {}

    public function execute(AttendanceCorrectionRequest $correction, ?int $appliedByUserId = null): void
    {
        if ($correction->status !== AttendanceCorrectionRequest::STATUS_APPROVED) {
            throw new RuntimeException("Correction request #{$correction->id} must be approved before it can be applied (current status: {$correction->status}).");
        }

        DB::transaction(function () use ($correction, $appliedByUserId) {
            $company = Company::findOrFail($correction->company_id);
            $previousDayStatus = AttendanceDailyResult::query()
                ->where('company_id', $correction->company_id)
                ->where('employee_id', $correction->employee_id)
                ->whereDate('date', $correction->date)
                ->value('day_status');

            match ($correction->correction_type) {
                AttendanceCorrectionRequest::TYPE_ADD_IN, AttendanceCorrectionRequest::TYPE_EDIT_IN => $this->recordRawMovementAction->execute($company, [
                    'employee_id' => $correction->employee_id,
                    'occurred_at' => $correction->new_time,
                    'movement_type' => 'in',
                    'source' => 'correction',
                    'raw_payload' => ['correction_request_id' => $correction->id],
                ]),
                AttendanceCorrectionRequest::TYPE_ADD_OUT, AttendanceCorrectionRequest::TYPE_EDIT_OUT => $this->recordRawMovementAction->execute($company, [
                    'employee_id' => $correction->employee_id,
                    'occurred_at' => $correction->new_time,
                    'movement_type' => 'out',
                    'source' => 'correction',
                    'raw_payload' => ['correction_request_id' => $correction->id],
                ]),
                AttendanceCorrectionRequest::TYPE_DELETE_DUPLICATE => $correction->targetMovement?->update(['status' => 'ignored']),
                default => null,
            };

            $result = $this->calculateDailyAttendanceAction->execute(
                $correction->employee,
                $correction->date->toDateString(),
                null,
                $correction->id,
            );

            $actingUserId = $appliedByUserId
                ?? $correction->decided_by_user_id
                ?? $correction->requested_by_user_id;
            if ($actingUserId !== null) {
                $this->retroactiveFromAttendance->execute(
                    $correction->employee,
                    $correction->date->toDateString(),
                    $previousDayStatus,
                    (string) $result->day_status,
                    $actingUserId,
                    $correction->id,
                );
            }

            $correction->update(['status' => AttendanceCorrectionRequest::STATUS_APPLIED]);
        });
    }
}
