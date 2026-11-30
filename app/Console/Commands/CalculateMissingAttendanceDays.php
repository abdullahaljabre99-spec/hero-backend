<?php

namespace App\Console\Commands;

use App\Application\Actions\Attendance\CalculateDailyAttendanceAction;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Build a daily attendance result for active, shift-scheduled employees who
 * have not produced a result yet. The calculation engine marks no-punch days
 * as potential_absence and still accounts for weekly rest days, holidays and
 * approved leave. It never turns a missing punch into a final absence.
 */
class CalculateMissingAttendanceDays extends Command
{
    protected $signature = 'attendance:calculate-missing-days {--date= : Company-local date to process (YYYY-MM-DD)}';

    protected $description = 'Create missing daily attendance results for employees with an active shift assignment';

    public function handle(CalculateDailyAttendanceAction $calculate): int
    {
        $requestedDate = $this->option('date');
        if ($requestedDate !== null && ! CarbonImmutable::hasFormat($requestedDate, 'Y-m-d')) {
            $this->error('The --date option must use YYYY-MM-DD format.');

            return self::FAILURE;
        }
        $processed = 0;
        $skipped = 0;

        Company::query()->with('settings')->orderBy('id')->chunkById(100, function ($companies) use ($requestedDate, $calculate, &$processed, &$skipped) {
            foreach ($companies as $company) {
                $timezone = $company->settings?->timezone ?: config('app.timezone', 'UTC');
                try {
                    $localNow = CarbonImmutable::now($timezone);
                } catch (\Throwable) {
                    $localNow = CarbonImmutable::now(config('app.timezone', 'UTC'));
                }

                // Give the company's scheduled shifts time to finish before
                // evaluating the previous local day for missing punches.
                if ($requestedDate === null && $localNow->hour < 12) {
                    continue;
                }

                $date = $requestedDate
                    ? CarbonImmutable::parse($requestedDate, $timezone)->toDateString()
                    : $localNow->subDay()->toDateString();

                $assignments = EmployeeScheduleAssignment::query()
                    ->with(['employee', 'shift', 'workSchedule.shift'])
                    ->where('company_id', $company->id)
                    ->activeOn($date)
                    ->whereHas('employee', function ($query) use ($date) {
                        $query->where('status', 'active')
                            ->where(function ($query) use ($date) {
                                $query->whereNull('work_start_date')->orWhereDate('work_start_date', '<=', $date);
                            })
                            ->where(function ($query) use ($date) {
                                $query->whereNull('termination_date')->orWhereDate('termination_date', '>=', $date);
                            });
                    })
                    ->get();

                foreach ($assignments as $assignment) {
                    $employee = $assignment->employee;
                    $shift = $assignment->shift ?? $assignment->workSchedule?->shift;

                    // The current calculation engine derives attendance
                    // expectations from a shift. Do not infer an absence for
                    // no-punch or unconfigured schedules.
                    if ($employee === null || $shift === null || $shift->status !== 'active') {
                        $skipped++;
                        continue;
                    }

                    $hasResult = AttendanceDailyResult::query()
                        ->where('company_id', $company->id)
                        ->where('employee_id', $employee->id)
                        ->whereDate('date', $date)
                        ->exists();

                    if ($hasResult) {
                        continue;
                    }

                    $calculate->execute($employee, $date);
                    $processed++;
                }
            }
        });

        $this->info("Created {$processed} daily attendance result(s); skipped {$skipped} employee assignment(s) without an active shift.");

        return self::SUCCESS;
    }
}
