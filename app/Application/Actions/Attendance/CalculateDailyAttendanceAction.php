<?php

namespace App\Application\Actions\Attendance;

use App\Application\Actions\Payroll\CreateRetroactiveAdjustmentFromAttendanceAction;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Attendance\Services\AttendanceCalculationService;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Services\LeaveConflictDetectionService;
use Illuminate\Support\Facades\DB;

class CalculateDailyAttendanceAction
{
    public function __construct(
        private readonly AttendanceCalculationService $calculationService,
        private readonly CreateRetroactiveAdjustmentFromAttendanceAction $retroactiveFromAttendance,
        private readonly LeaveConflictDetectionService $leaveConflictDetection,
    ) {}

    /**
     * Recalculation OVERWRITES the daily_results row (bumping
     * calculation_version) — the raw movements it was computed from are
     * never touched. This is the raw/calculated separation
     * (docs/DATABASE.md §17) enforced structurally: nothing in this
     * class ever writes to attendance_raw_movements.
     */
    /**
     * Phase 10 (ADR-29): when an acting user is supplied and the day falls
     * in an already-closed payroll period, an absence-status change is
     * carried into the next open payroll as a retroactive adjustment
     * (same transaction). The closed payroll is never touched. Without an
     * acting user (no attributable created_by) nothing is created.
     */
    public function execute(Employee $employee, string $date, ?int $actingUserId = null, ?int $correctionId = null): AttendanceDailyResult
    {
        $calculation = $this->calculationService->calculate($employee, $date);

        return DB::transaction(function () use ($employee, $date, $calculation, $actingUserId, $correctionId) {
            $existing = AttendanceDailyResult::query()
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)
                ->whereDate('date', $date)
                ->first();

            $attributes = [
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'date' => $date,
                'shift_id' => $calculation['shift_id'],
                'first_in' => $calculation['first_in'],
                'first_out' => $calculation['first_out'],
                'second_in' => $calculation['second_in'],
                'second_out' => $calculation['second_out'],
                'work_minutes' => $calculation['work_minutes'],
                'late_minutes' => $calculation['late_minutes'],
                'early_exit_minutes' => $calculation['early_exit_minutes'],
                'overtime_candidate_minutes' => $calculation['overtime_candidate_minutes'],
                'day_status' => $calculation['day_status'],
                'conflict_status' => $calculation['conflict_status'],
                'calculation_version' => $existing ? $existing->calculation_version + 1 : 1,
                'calculated_at' => now(),
            ];

            $previousDayStatus = $existing?->day_status;

            $result = $existing
                ? tap($existing)->update($attributes)
                : AttendanceDailyResult::create($attributes);

            $this->leaveConflictDetection->recordPunchConflictsForApprovedLeave($employee, $date);

            // Prior OPEN exceptions for this day are superseded by a
            // fresh detection pass, not silently deleted — closing them
            // out as "resolved" would misrepresent an actual human
            // resolution, so instead we simply do not duplicate an
            // already-open exception of the same type, and let already
            // resolved ones stand as history.
            $detectedTypes = collect($calculation['exceptions'])->pluck('type')->all();

            foreach ([AttendanceException::TYPE_MISSING_IN, AttendanceException::TYPE_MISSING_OUT] as $pairType) {
                if (in_array($pairType, $detectedTypes, true)) {
                    continue;
                }

                AttendanceException::query()
                    ->where('company_id', $employee->company_id)
                    ->where('employee_id', $employee->id)
                    ->whereDate('date', $date)
                    ->where('exception_type', $pairType)
                    ->where('status', AttendanceException::STATUS_OPEN)
                    ->update([
                        'status' => AttendanceException::STATUS_RESOLVED,
                        'resolved_at' => now(),
                        'resolution_note' => 'تم اكتمال زوج الدخول والخروج تلقائيًا بعد استيراد الحركات.',
                    ]);
            }

            foreach ($calculation['exceptions'] as $exception) {
                $alreadyOpen = AttendanceException::query()
                    ->where('company_id', $employee->company_id)
                    ->where('employee_id', $employee->id)
                    ->where('date', $date)
                    ->where('exception_type', $exception['type'])
                    ->where('status', AttendanceException::STATUS_OPEN)
                    ->exists();

                if (! $alreadyOpen) {
                    AttendanceException::create([
                        'company_id' => $employee->company_id,
                        'employee_id' => $employee->id,
                        'date' => $date,
                        'attendance_daily_result_id' => $result->id,
                        'exception_type' => $exception['type'],
                        'status' => AttendanceException::STATUS_OPEN,
                        'details' => $exception['details'],
                    ]);
                }
            }

            if ($actingUserId !== null) {
                $this->retroactiveFromAttendance->execute(
                    $employee,
                    $date,
                    $previousDayStatus,
                    (string) $calculation['day_status'],
                    $actingUserId,
                    $correctionId,
                );
            }

            return $result->fresh();
        });
    }
}
