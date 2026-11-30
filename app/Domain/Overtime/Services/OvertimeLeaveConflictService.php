<?php

namespace App\Domain\Overtime\Services;

use App\Domain\Leave\Models\LeaveConflict;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Overtime\Models\OvertimeAssignment;
use Illuminate\Support\Facades\Schema;

/**
 * docs/CLAUDE.md §17 "Leave and Attendance Conflict": "Overtime assignment
 * + approved leave must create a warning and must not be automatically
 * approved. Never silently delete one operation to resolve a conflict."
 * docs/MODULES.md §16 "Approved leave + overtime assignment -> Warn and
 * do not auto-approve overtime."
 *
 * This is a Phase 8 -> Leave integration point, not a Leave redesign
 * (task instructions: "reuse existing ... Leave contracts/services where
 * Phase 8 requires integration"; "do not redesign Leave"). It only
 * reuses the already-existing, already-generic App\Domain\Leave\Models\
 * LeaveConflict table, whose migration
 * (2026_09_20_000005_create_leave_conflicts_table.php) explicitly
 * documents `conflict_type = 'overtime_on_approved_leave'` and a generic
 * `related_type`/`related_id` pair "once Phase 8 exists" — this service
 * is exactly that anticipated Phase 8 caller. No Leave file is modified;
 * existing LeaveConflictController/ResolveLeaveConflictAction already
 * work generically against any conflict_type and are reused as-is for
 * reviewing/resolving these rows.
 */
class OvertimeLeaveConflictService
{
    private const CONFLICT_TYPE = 'overtime_on_approved_leave';

    /**
     * True if an unresolved conflict exists (whether just recorded now or
     * already open from a previous check) — callers use this to decide
     * whether an approval must be blocked.
     */
    public function hasOpenConflict(OvertimeAssignment $assignment): bool
    {
        if (! Schema::hasTable('leave_conflicts')) {
            return false;
        }

        return LeaveConflict::forCompany($assignment->company_id)
            ->where('employee_id', $assignment->employee_id)
            ->where('related_type', 'overtime_assignment')
            ->where('related_id', $assignment->id)
            ->where('conflict_type', self::CONFLICT_TYPE)
            ->where('status', 'open')
            ->exists();
    }

    /**
     * Detects an approved leave request overlapping the assignment's
     * date and records a LeaveConflict warning if one is found and not
     * already recorded. Returns true when a conflict is open (newly
     * created or pre-existing) after this call.
     */
    public function detectAndRecord(OvertimeAssignment $assignment): bool
    {
        if (! Schema::hasTable('leave_requests') || ! Schema::hasTable('leave_conflicts')) {
            return false;
        }

        $conflictingLeave = LeaveRequest::withoutGlobalScopes()
            ->where('company_id', $assignment->company_id)
            ->where('employee_id', $assignment->employee_id)
            ->where('status', 'approved')
            ->where('start_date', '<=', $assignment->date->toDateString())
            ->where('end_date', '>=', $assignment->date->toDateString())
            ->first();

        if ($conflictingLeave === null) {
            return false;
        }

        $existing = LeaveConflict::forCompany($assignment->company_id)
            ->where('employee_id', $assignment->employee_id)
            ->where('related_type', 'overtime_assignment')
            ->where('related_id', $assignment->id)
            ->where('conflict_type', self::CONFLICT_TYPE)
            ->first();

        if ($existing !== null) {
            return $existing->status === 'open';
        }

        LeaveConflict::create([
            'company_id' => $assignment->company_id,
            'employee_id' => $assignment->employee_id,
            'leave_request_id' => $conflictingLeave->id,
            'conflict_date' => $assignment->date->toDateString(),
            'conflict_type' => self::CONFLICT_TYPE,
            'related_type' => 'overtime_assignment',
            'related_id' => $assignment->id,
            'status' => 'open',
        ]);

        return true;
    }
}
