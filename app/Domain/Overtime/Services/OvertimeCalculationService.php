<?php

namespace App\Domain\Overtime\Services;

use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Models\Holiday;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeRule;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use Carbon\Carbon;

/**
 * The Overtime <-> Attendance integration boundary (docs/CLAUDE.md §20,
 * docs/ARCHITECTURE.md §16 "Overtime Approved for Payroll -> Attendance
 * Evidence -> Overtime Record"; docs/WORKFLOWS.md §11 "Calculation
 * inputs": approved assignment, actual punches, shift, company rules,
 * minimum/maximum overtime, day type).
 *
 * This service is read-only against Attendance: it never writes to
 * attendance_raw_movements or attendance_daily_results (raw-movement
 * immutability, ARCHITECTURE.md §12/§19, and Attendance is explicitly
 * out of Phase 8's redesign scope). It reuses the REAL
 * AttendanceCalculationService's output column,
 * attendance_daily_results.overtime_candidate_minutes, as the raw
 * "actual punches" evidence signal — the exact documented boundary
 * (docs/CLAUDE.md §13: "Overtime must NOT simply mean punch_time >
 * shift_end" is already enforced once, inside Attendance's own
 * calculation; this service does not recompute or second-guess it, only
 * reads it).
 *
 * Critical rule enforced here (docs/CLAUDE.md §20/§57, docs/WORKFLOWS.md
 * §11): no sufficient punch evidence means overtime cannot normally be
 * approved as payable overtime. This service never marks a result
 * eligible for hours approval when evidence is missing or the assigned
 * employee has zero observed excess time.
 */
class OvertimeCalculationService
{
    /**
     * @return array{
     *     attendance_daily_result_id: int|null,
     *     shift_id: int|null,
     *     actual_minutes: int|null,
     *     day_type: string,
     *     status: string,
     *     rejection_reason: string|null,
     * }
     */
    public function calculate(OvertimeAssignment $assignment, OvertimeRule $rule): array
    {
        $dailyResult = AttendanceDailyResult::withoutGlobalScopes()
            ->where('company_id', $assignment->company_id)
            ->where('employee_id', $assignment->employee_id)
            ->whereDate('date', $assignment->date)
            ->first();

        $dayType = $this->determineDayType($assignment, $dailyResult);

        if ($dailyResult === null || $dailyResult->first_in === null) {
            return [
                'attendance_daily_result_id' => $dailyResult?->id,
                'shift_id' => $dailyResult?->shift_id,
                'actual_minutes' => null,
                'day_type' => $dayType,
                'status' => 'insufficient_evidence',
                'rejection_reason' => 'No attendance punches were found for this employee on the assignment date.',
            ];
        }

        $actualMinutes = (int) $dailyResult->overtime_candidate_minutes;

        if ($actualMinutes <= 0) {
            return [
                'attendance_daily_result_id' => $dailyResult->id,
                'shift_id' => $dailyResult->shift_id,
                'actual_minutes' => 0,
                'day_type' => $dayType,
                'status' => 'insufficient_evidence',
                'rejection_reason' => 'Attendance shows no time worked beyond the shift end for this date.',
            ];
        }

        if ($actualMinutes < $rule->minimum_overtime_minutes) {
            return [
                'attendance_daily_result_id' => $dailyResult->id,
                'shift_id' => $dailyResult->shift_id,
                'actual_minutes' => $actualMinutes,
                'day_type' => $dayType,
                'status' => 'insufficient_evidence',
                'rejection_reason' => sprintf(
                    'Observed overtime of %d minute(s) is below the configured minimum of %d minute(s).',
                    $actualMinutes,
                    $rule->minimum_overtime_minutes
                ),
            ];
        }

        return [
            'attendance_daily_result_id' => $dailyResult->id,
            'shift_id' => $dailyResult->shift_id,
            'actual_minutes' => $actualMinutes,
            'day_type' => $dayType,
            'status' => 'pending_hours_approval',
            'rejection_reason' => null,
        ];
    }

    /**
     * Suggests an approved_minutes value from actual_minutes: capped at
     * the rule's per-assignment maximum (if any) and rounded per the
     * rule's rounding configuration. This is only ever a SUGGESTION for
     * the hours-approval action's default — the acting user may always
     * override it within the documented bounds (docs/WORKFLOWS.md §11:
     * "actual hours lower/higher than assignment follow company policy").
     */
    public function suggestApprovedMinutes(int $actualMinutes, OvertimeRule $rule): int
    {
        $capped = $rule->maximum_overtime_minutes_per_assignment !== null
            ? min($actualMinutes, $rule->maximum_overtime_minutes_per_assignment)
            : $actualMinutes;

        return $rule->round($capped);
    }

    private function determineDayType(OvertimeAssignment $assignment, ?AttendanceDailyResult $dailyResult): string
    {
        $date = $assignment->date->toDateString();

        $isHoliday = Holiday::withoutGlobalScopes()
            ->where('company_id', $assignment->company_id)
            ->whereDate('date', $date)
            ->where(function ($q) use ($assignment) {
                $q->whereNull('branch_id')
                    ->orWhere('branch_id', $assignment->employee?->branch_id);
            })
            ->exists();

        if ($isHoliday) {
            return 'holiday';
        }

        $shift = $dailyResult?->shift;

        if ($shift === null) {
            $scheduleAssignment = EmployeeScheduleAssignment::withoutGlobalScopes()
                ->where('company_id', $assignment->company_id)
                ->where('employee_id', $assignment->employee_id)
                ->activeOn($date)
                ->latest('effective_date')
                ->first();

            $shift = $scheduleAssignment?->shift ?? $scheduleAssignment?->workSchedule?->shift;
        }

        if ($shift !== null && ! in_array((int) Carbon::parse($date)->isoWeekday(), $shift->workdays ?? [], true)) {
            return 'weekend';
        }

        return 'normal';
    }
}
