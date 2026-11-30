<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Models\Holiday;
use App\Domain\Employee\Models\Employee;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use App\Domain\Shift\Models\Shift;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The daily attendance calculation pipeline (docs/ARCHITECTURE.md §20,
 * docs/CLAUDE.md §13). Combines: employee schedule/shift, raw punches,
 * official holidays, and weekly holidays (derived from the shift's
 * workdays list). Approved leave and tasks/assignments are explicitly
 * NOT inputs here — Leave is Phase 7 and Overtime assignments are
 * Phase 8, neither exists yet, so this pipeline cannot and does not
 * pretend to account for them. A day that would otherwise be leave is
 * calculated purely from punches/holidays in this phase; wiring leave
 * data into day_status is a Phase 7 integration point, not invented
 * here.
 *
 * Critical rule enforced throughout (docs/CLAUDE.md §13/§20): time after
 * shift end is NEVER treated as approved overtime. This service only
 * ever produces an `overtime_candidate_minutes` signal — a raw
 * observation, not a payable/approved amount. No code path in this
 * phase marks it approved.
 */
class AttendanceCalculationService
{
    /**
     * Consecutive same-direction punches (two "in"s or two "out"s) within
     * this many minutes of each other are treated as a duplicate/bounce
     * punch, not two separate events. The specification does not define
     * an exact threshold ("duplicate consecutive entries" only), so this
     * is a reasonable, clearly documented default rather than an
     * invented business rule presented as authoritative.
     */
    private const DUPLICATE_PUNCH_WINDOW_MINUTES = 5;

    private const LEAVE_DAY_STATUS = 'leave';

    /**
     * @return array{
     *     day_status: string,
     *     shift_id: int|null,
     *     first_in: ?Carbon,
     *     first_out: ?Carbon,
     *     second_in: ?Carbon,
     *     second_out: ?Carbon,
     *     work_minutes: int,
     *     late_minutes: int,
     *     early_exit_minutes: int,
     *     overtime_candidate_minutes: int,
     *     conflict_status: string,
     *     exceptions: array<int, array{type: string, details: string}>,
     * }
     */
    public function calculate(Employee $employee, string $date): array
    {
        $assignment = EmployeeScheduleAssignment::query()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->activeOn($date)
            ->latest('effective_date')
            ->first();

        $shift = $assignment?->shift ?? $assignment?->workSchedule?->shift;

        $isHoliday = Holiday::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->whereDate('date', $date)
            ->where(function ($q) use ($employee) {
                $q->whereNull('branch_id')
                    ->orWhere('branch_id', $employee->branch_id);
            })
            ->exists();

        $movements = AttendanceRawMovement::query()
            ->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'ignored')
            ->whereDate('occurred_at', $date)
            ->orderBy('occurred_at')
            ->get();

        $exceptions = [];

        if ($isHoliday) {
            return $this->emptyResult('holiday', $shift, $exceptions);
        }

        $isWeeklyHoliday = $shift !== null
            && ! in_array(
                (int) Carbon::parse($date)->isoWeekday(),
                $shift->workdays ?? [],
                true
            );

        if ($isWeeklyHoliday) {
            return $this->emptyResult('weekly_holiday', $shift, $exceptions);
        }

        if ($movements->isEmpty() && $this->hasApprovedFullDayLeave($employee, $date)) {
            // Preserve the leave effect already applied by the Leave integration;
            // otherwise a no-punch recalculation would overwrite it as absence.
            return $this->emptyResult(self::LEAVE_DAY_STATUS, $shift, $exceptions);
        }

        if ($movements->isEmpty()) {
            $exceptions[] = [
                'type' => AttendanceException::TYPE_POTENTIAL_ABSENCE,
                'details' => 'No punches, no holiday, no leave data available in this phase.',
            ];

            return $this->emptyResult('potential_absence', $shift, $exceptions);
        }

        [$deduped, $duplicateExceptions] = $this->dedupeConsecutivePunches($movements);
        $exceptions = array_merge($exceptions, $duplicateExceptions);

        if ($shift !== null) {
            $exceptions = array_merge(
                $exceptions,
                $this->detectOutsideShiftPunches($deduped, $shift, $date)
            );
        }

        [$firstIn, $firstOut, $secondIn, $secondOut, $pairExceptions] = $this->pairPunches($deduped);
        $exceptions = array_merge($exceptions, $pairExceptions);

        $workMinutes = $this->calculateWorkMinutes(
            $firstIn,
            $firstOut,
            $secondIn,
            $secondOut,
            $shift
        );

        $lateMinutes = $this->calculateLateMinutes($firstIn, $shift, $date);

        $earlyExitMinutes = $this->calculateEarlyExitMinutes(
            $secondOut ?? $firstOut,
            $shift,
            $date
        );

        $overtimeCandidateMinutes = $this->calculateOvertimeCandidateMinutes(
            $secondOut ?? $firstOut,
            $shift,
            $date
        );

        return [
            // A movement alone is not proof that the employee checked in:
            // an out-only day keeps its out timestamp, records the missing-in
            // exception, and remains a potential absence for HR review.
            'day_status' => $firstIn === null ? 'potential_absence' : 'present',
            'shift_id' => $shift?->id,
            'first_in' => $firstIn,
            'first_out' => $firstOut,
            'second_in' => $secondIn,
            'second_out' => $secondOut,
            'work_minutes' => $workMinutes,
            'late_minutes' => $lateMinutes,
            'early_exit_minutes' => $earlyExitMinutes,
            'overtime_candidate_minutes' => $overtimeCandidateMinutes,
            'conflict_status' => empty($exceptions) ? 'clean' : 'conflict',
            'exceptions' => $exceptions,
        ];
    }

    /**
     * True when an APPROVED leave request of an attendance-affecting leave type covers the whole day.
     * Half-day boundary handling is not defined here; those dates retain the existing no-punch behavior.
     * Read-only; touches no leave data.
     */
    private function hasApprovedFullDayLeave(Employee $employee, string $date): bool
    {
        $day = Carbon::parse($date)->toDateString();

        return DB::table('leave_requests')
            ->join('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id')
            ->where('leave_requests.company_id', $employee->company_id)
            ->where('leave_requests.employee_id', $employee->id)
            ->where('leave_requests.status', 'approved')
            ->where('leave_types.affects_attendance', true)
            ->whereDate('leave_requests.start_date', '<=', $day)
            ->whereDate('leave_requests.end_date', '>=', $day)
            ->whereNot(function ($q) use ($day) {
                $q->where(function ($start) use ($day) {
                    $start->whereDate('leave_requests.start_date', '=', $day)
                        ->where('leave_requests.half_day_start', true);
                })->orWhere(function ($end) use ($day) {
                    $end->whereDate('leave_requests.end_date', '=', $day)
                        ->where('leave_requests.half_day_end', true);
                });
            })
            ->exists();
    }

    private function emptyResult(string $status, ?Shift $shift, array $exceptions): array
    {
        return [
            'day_status' => $status,
            'shift_id' => $shift?->id,
            'first_in' => null,
            'first_out' => null,
            'second_in' => null,
            'second_out' => null,
            'work_minutes' => 0,
            'late_minutes' => 0,
            'early_exit_minutes' => 0,
            'overtime_candidate_minutes' => 0,
            'conflict_status' => empty($exceptions) ? 'clean' : 'conflict',
            'exceptions' => $exceptions,
        ];
    }

    /**
     * @return array{
     *     0: Collection,
     *     1: array<int, array{type:string,details:string}>
     * }
     */
    private function dedupeConsecutivePunches($movements): array
    {
        $kept = collect();
        $exceptions = [];
        $previous = null;

        foreach ($movements as $movement) {
            if (
                $previous !== null
                && $previous->movement_type === $movement->movement_type
                && $movement->movement_type !== null
                && Carbon::parse($movement->occurred_at)
                    ->diffInMinutes(Carbon::parse($previous->occurred_at)) <= self::DUPLICATE_PUNCH_WINDOW_MINUTES
            ) {
                $exceptions[] = [
                    'type' => AttendanceException::TYPE_DUPLICATE_PUNCH,
                    'details' => "Duplicate {$movement->movement_type} punch at {$movement->occurred_at} within "
                        .self::DUPLICATE_PUNCH_WINDOW_MINUTES
                        .' minutes of the previous punch (raw movement preserved, excluded from pairing).',
                ];

                continue;
            }

            $kept->push($movement);
            $previous = $movement;
        }

        return [$kept, $exceptions];
    }

    private function detectOutsideShiftPunches($movements, Shift $shift, string $date): array
    {
        $exceptions = [];

        $windowStart = Carbon::parse(
            $date.' '.$shift->start_time
        )->subMinutes($shift->grace_period_minutes);

        $windowEnd = Carbon::parse(
            $date.' '.$shift->end_time
        );

        if ($shift->crossesMidnight()) {
            $windowEnd->addDay();
        }

        $windowEnd->addMinutes($shift->overtime_allowed_after_minutes ?? 240);

        foreach ($movements as $movement) {
            $occurredAt = Carbon::parse($movement->occurred_at);

            if ($occurredAt->lt($windowStart) || $occurredAt->gt($windowEnd)) {
                $exceptions[] = [
                    'type' => AttendanceException::TYPE_OUTSIDE_SHIFT,
                    'details' => "Punch at {$movement->occurred_at} falls outside the assigned shift window.",
                ];
            }
        }

        return $exceptions;
    }

    /**
     * @return array{
     *     0: ?Carbon,
     *     1: ?Carbon,
     *     2: ?Carbon,
     *     3: ?Carbon,
     *     4: array<int, array{type:string,details:string}>
     * }
     */
    private function pairPunches($movements): array
    {
        $ins = $movements
            ->filter(fn ($m) => $m->movement_type === 'in')
            ->values();

        $outs = $movements
            ->filter(fn ($m) => $m->movement_type === 'out')
            ->values();

        // Movements with an unknown/null type, or a source that cannot
        // classify direction, are paired positionally as a fallback:
        // first punch of the day = in, last = out. This is a deliberate,
        // documented simplification for sources that cannot supply
        // movement_type (docs/DATABASE.md §15 allows it to be null).
        if ($ins->isEmpty() && $outs->isEmpty() && $movements->isNotEmpty()) {
            $ins = collect([$movements->first()]);
            $outs = $movements->count() > 1
                ? collect([$movements->last()])
                : collect();
        }

        $firstIn = $ins->first()
            ? Carbon::parse($ins->first()->occurred_at)
            : null;

        $firstOut = $outs->first()
            ? Carbon::parse($outs->first()->occurred_at)
            : null;

        $secondIn = $ins->count() > 1
            ? Carbon::parse($ins->get(1)->occurred_at)
            : null;

        $secondOut = $outs->count() > 1
            ? Carbon::parse($outs->get(1)->occurred_at)
            : null;

        $exceptions = [];

        if ($firstIn !== null && $ins->count() > $outs->count()) {
            $exceptions[] = [
                'type' => AttendanceException::TYPE_MISSING_OUT,
                'details' => 'An "in" punch has no matching "out" punch for this day.',
            ];
        }

        if ($firstOut !== null && $outs->count() > $ins->count()) {
            $exceptions[] = [
                'type' => AttendanceException::TYPE_MISSING_IN,
                'details' => 'An "out" punch has no matching "in" punch for this day.',
            ];
        }

        return [
            $firstIn,
            $firstOut,
            $secondIn,
            $secondOut,
            $exceptions,
        ];
    }

    private function calculateWorkMinutes(
        ?Carbon $firstIn,
        ?Carbon $firstOut,
        ?Carbon $secondIn,
        ?Carbon $secondOut,
        ?Shift $shift
    ): int {
        $minutes = 0;

        // diffInMinutes() is used in absolute mode so an anomalous
        // out-before-in ordering cannot produce negative work minutes.
        if ($firstIn !== null && $firstOut !== null) {
            $minutes += $firstIn->diffInMinutes($firstOut);
        }

        if ($secondIn !== null && $secondOut !== null) {
            $minutes += $secondIn->diffInMinutes($secondOut);
        }

        if (
            $secondIn === null
            && $secondOut === null
            && $shift !== null
            && $minutes > 0
        ) {
            $minutes = max(0, $minutes - $shift->break_minutes);
        }

        return (int) $minutes;
    }

    private function calculateLateMinutes(?Carbon $firstIn, ?Shift $shift, string $date): int
    {
        if ($firstIn === null || $shift === null) {
            return 0;
        }

        $graceEnd = Carbon::parse(
            $date.' '.$shift->start_time
        )->addMinutes($shift->grace_period_minutes);

        return $firstIn->gt($graceEnd)
            ? (int) $graceEnd->diffInMinutes($firstIn, true)
            : 0;
    }

    private function calculateEarlyExitMinutes(?Carbon $lastOut, ?Shift $shift, string $date): int
    {
        if ($lastOut === null || $shift === null) {
            return 0;
        }

        $threshold = Carbon::parse(
            $date.' '.$shift->end_time
        )->subMinutes($shift->early_exit_threshold_minutes);

        if ($shift->crossesMidnight()) {
            $threshold->addDay();
        }

        return $lastOut->lt($threshold)
            ? (int) $lastOut->diffInMinutes($threshold, true)
            : 0;
    }

    private function calculateOvertimeCandidateMinutes(
        ?Carbon $lastOut,
        ?Shift $shift,
        string $date
    ): int {
        if ($lastOut === null || $shift === null) {
            return 0;
        }

        $shiftEnd = Carbon::parse(
            $date.' '.$shift->end_time
        );

        if ($shift->crossesMidnight()) {
            $shiftEnd->addDay();
        }

        $overtimeStart = $shiftEnd->copy()->addMinutes(
            (int) ($shift->overtime_start_minutes ?? 0)
        );

        if (! $lastOut->gt($overtimeStart)) {
            return 0;
        }

        $candidate = (int) $overtimeStart->diffInMinutes($lastOut, true);
        $rules = is_array($shift->overtime_rules) ? $shift->overtime_rules : [];
        $minimum = (int) ($rules['minimum_minutes'] ?? 0);
        $maximum = (int) ($rules['maximum_minutes'] ?? 0);

        if ($minimum > 0 && $candidate < $minimum) {
            return 0;
        }

        if ($maximum > 0) {
            $candidate = min($candidate, $maximum);
        }

        return $candidate;
    }
}
