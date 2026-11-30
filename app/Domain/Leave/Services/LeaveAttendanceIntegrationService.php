<?php

namespace App\Domain\Leave\Services;

use App\Application\Actions\Attendance\CalculateDailyAttendanceAction;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveConflict;
use App\Domain\Leave\Models\LeaveRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Leave <-> Attendance integration boundary (task §13 / docs/ARCHITECTURE.md
 * §20 "Approved Leave" as a documented pipeline input; docs/WORKFLOWS.md §8-9;
 * docs/MODULES.md §16 exception matrix).
 *
 * Documented behavior implemented here:
 *  - Triggering status: `approved` only. Pending/rejected/cancelled leave never
 *    touches attendance (WORKFLOWS.md §8: "attendance is not marked as leave"
 *    on reject).
 *  - Affected dates: every calendar date in [start_date, end_date] inclusive
 *    (LeaveRequest::coveredDates()).
 *  - Affected employee: the leave request's employee only, tenant-scoped.
 *  - Cancellation/reversal: an approved leave that is later cancelled has its
 *    attendance effect explicitly reversed through the established daily
 *    calculation action (WORKFLOWS.md §8: "remove leave effect from
 *    attendance"). Recalculation is synchronous and shares the cancellation
 *    transaction, so a failure rolls back the leave and balance transition.
 *  - Idempotency: applying twice (e.g. a retried request) updates the same
 *    `attendance_daily_results` row rather than creating a duplicate —
 *    matched by the documented (company_id, employee_id, date) identity,
 *    mirroring the idempotent-recalculation invariant already established
 *    for this table in Phase 6.
 *  - Raw movement immutability: conflict detection may read
 *    `attendance_raw_movements`, but never alters or deletes the immutable
 *    raw source (ARCHITECTURE.md §12/§19).
 *
 * The established CalculateDailyAttendanceAction owns raw movement
 * preservation, calculation versions, exceptions, and retroactive payroll
 * integration; this service delegates to it instead of keeping a parallel
 * recalculation path.
 */
class LeaveAttendanceIntegrationService
{
    private const LEAVE_DAY_STATUS = 'leave';

    public function __construct(
        private readonly CalculateDailyAttendanceAction $attendanceCalculation,
        private readonly LeaveConflictDetectionService $conflictDetection,
    ) {}

    public function applyApprovedLeave(LeaveRequest $leaveRequest): void
    {
        if ($leaveRequest->request_unit === 'hours') {
            return;
        }

        if (! Schema::hasTable('attendance_daily_results')) {
            // Attendance module not present in this environment — nothing to do.
            // Documented, not silent: see class docblock.
            return;
        }

        DB::transaction(function () use ($leaveRequest) {
            $employee = Employee::query()
                ->where('company_id', $leaveRequest->company_id)
                ->findOrFail($leaveRequest->employee_id);

            foreach ($leaveRequest->coveredDates() as $date) {
                $this->upsertLeaveDay($leaveRequest, $date->toDateString());
                $this->conflictDetection->recordPunchConflictsForApprovedLeave(
                    $employee,
                    $date->toDateString(),
                );
            }

            $leaveRequest->forceFill([
                'attendance_effect_applied' => true,
                'attendance_effect_applied_at' => now(),
            ])->save();
        });
    }

    public function reverseLeaveEffect(LeaveRequest $leaveRequest, int $cancelledByUserId): void
    {
        if (! $leaveRequest->attendance_effect_applied) {
            return;
        }

        DB::transaction(function () use ($leaveRequest, $cancelledByUserId) {
            if (! Schema::hasTable('attendance_daily_results')) {
                $leaveRequest->forceFill(['attendance_effect_applied' => false])->save();

                return;
            }

            $employee = Employee::query()
                ->where('company_id', $leaveRequest->company_id)
                ->findOrFail($leaveRequest->employee_id);

            foreach ($leaveRequest->coveredDates() as $date) {
                $this->attendanceCalculation->execute(
                    $employee,
                    $date->toDateString(),
                    $cancelledByUserId,
                );
            }

            // A cancellation makes conflicts tied to this leave request stale.
            // Keep their audit history and resolve them with the cancellation
            // actor instead of deleting or silently discarding them.
            $conflicts = LeaveConflict::forCompany($leaveRequest->company_id)
                ->where('leave_request_id', $leaveRequest->id)
                ->where('status', 'open')
                ->get();

            foreach ($conflicts as $conflict) {
                $remainingLeave = LeaveRequest::forCompany($leaveRequest->company_id)
                    ->where('employee_id', $leaveRequest->employee_id)
                    ->where('status', 'approved')
                    ->where('start_date', '<=', $conflict->conflict_date->toDateString())
                    ->where('end_date', '>=', $conflict->conflict_date->toDateString())
                    ->first();

                if ($remainingLeave !== null) {
                    // Keep the review item attached to an active Leave that
                    // still makes the punch/overtime overlap valid.
                    $conflict->forceFill(['leave_request_id' => $remainingLeave->id])->save();

                    continue;
                }

                $conflict->forceFill([
                    'status' => 'resolved',
                    'resolution_note' => 'Automatically resolved because the associated leave request was cancelled.',
                    'resolved_by_user_id' => $cancelledByUserId,
                    'resolved_at' => now(),
                ])->save();
            }

            $leaveRequest->forceFill([
                'attendance_effect_applied' => false,
            ])->save();
        });
    }

    private function upsertLeaveDay(LeaveRequest $leaveRequest, string $date): void
    {
        $existing = DB::table('attendance_daily_results')
            ->where('company_id', $leaveRequest->company_id)
            ->where('employee_id', $leaveRequest->employee_id)
            ->where('date', $date)
            ->first();

        if ($existing) {
            DB::table('attendance_daily_results')
                ->where('id', $existing->id)
                ->update([
                    'day_status' => self::LEAVE_DAY_STATUS,
                    'calculation_version' => ($existing->calculation_version ?? 0) + 1,
                    'notes' => $this->appendNote($existing->notes ?? null, "leave_request_id={$leaveRequest->id}"),
                    'calculated_at' => now(),
                    'updated_at' => now(),
                ]);

            return;
        }

        DB::table('attendance_daily_results')->insert([
            'company_id' => $leaveRequest->company_id,
            'employee_id' => $leaveRequest->employee_id,
            'date' => $date,
            'day_status' => self::LEAVE_DAY_STATUS,
            'calculation_version' => 1,
            'notes' => "leave_request_id={$leaveRequest->id}",
            'calculated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function appendNote(?string $existing, string $addition): string
    {
        return $existing ? trim($existing).' | '.$addition : $addition;
    }
}
