<?php

namespace App\Domain\Leave\Services;

use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveConflict;
use App\Domain\Leave\Models\LeaveRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records punch-on-approved-leave review items from either side of the
 * integration: leave approval or a later attendance calculation.
 */
class LeaveConflictDetectionService
{
    public function recordPunchConflictsForApprovedLeave(Employee $employee, string $date): void
    {
        if (! Schema::hasTable('attendance_raw_movements')) {
            return;
        }

        DB::transaction(function () use ($employee, $date): void {
            // Serialize conflict detection for the same approved leave. Both
            // the approval path and later attendance recalculation lock this
            // parent row before checking/creating the dated conflict, so two
            // concurrent callers cannot both pass the existence check.
            $leaveRequests = LeaveRequest::forCompany($employee->company_id)
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereDate('start_date', '<=', $date)
                ->whereDate('end_date', '>=', $date)
                ->whereHas('leaveType', fn ($query) => $query->where('affects_attendance', true))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($leaveRequests->isEmpty()) {
                return;
            }

            $hasPunch = DB::table('attendance_raw_movements')
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)
                ->whereDate('occurred_at', $date)
                ->exists();

            if (! $hasPunch) {
                return;
            }

            foreach ($leaveRequests as $leaveRequest) {
                $alreadyRecorded = LeaveConflict::forCompany($leaveRequest->company_id)
                    ->where('leave_request_id', $leaveRequest->id)
                    ->whereDate('conflict_date', $date)
                    ->where('conflict_type', 'punch_on_approved_leave')
                    ->exists();

                if ($alreadyRecorded) {
                    continue;
                }

                LeaveConflict::create([
                    'company_id' => $leaveRequest->company_id,
                    'employee_id' => $leaveRequest->employee_id,
                    'leave_request_id' => $leaveRequest->id,
                    'conflict_date' => $date,
                    'conflict_type' => 'punch_on_approved_leave',
                    'status' => 'open',
                ]);
            }
        });
    }
}
