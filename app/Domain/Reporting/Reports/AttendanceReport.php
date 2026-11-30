<?php

namespace App\Domain\Reporting\Reports;

use App\Application\DTOs\Reporting\EmployeeScope;
use App\Application\DTOs\Reporting\ReportFilters;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use Illuminate\Support\Facades\DB;

/**
 * Per-employee sums over attendance_daily_results.date within the period, as
 * persisted by Phase 6 (never recomputed). `status` filters day_status.
 * days = rows; absent_days/present_days count day_status 'absent'/'present';
 * late_days counts rows with late_minutes > 0.
 */
class AttendanceReport extends BaseReport
{
    public function key(): string
    {
        return 'attendance';
    }

    public function extraPermissions(): array
    {
        return ['attendance.view'];
    }

    public function metrics(): array
    {
        return [
            'days' => 'int', 'present_days' => 'int', 'absent_days' => 'int', 'late_days' => 'int',
            'work_minutes' => 'int', 'late_minutes' => 'int', 'early_exit_minutes' => 'int',
            'overtime_candidate_minutes' => 'int',
        ];
    }

    public function facts(int $companyId, ReportFilters $filters, EmployeeScope $scope): iterable
    {
        $q = DB::table('attendance_daily_results')
            ->where('company_id', $companyId)
            ->whereIn('employee_id', $this->visibleEmployees($companyId, $filters, $scope))
            ->select('employee_id', 'date', 'day_status', 'work_minutes', 'late_minutes', 'early_exit_minutes', 'overtime_candidate_minutes');
        $this->inPeriod($q, 'date', $filters);

        if ($filters->status !== null) {
            $q->where('day_status', $filters->status);
        }

        foreach ($q->orderBy('id')->cursor() as $r) {
            yield [
                'employee_id' => (int) $r->employee_id,
                'date' => substr((string) $r->date, 0, 10),
                'group' => [],
                'metrics' => [
                    'days' => 1,
                    'present_days' => $r->day_status === AttendanceDailyResult::STATUS_PRESENT ? 1 : 0,
                    'absent_days' => $r->day_status === AttendanceDailyResult::STATUS_ABSENT ? 1 : 0,
                    'late_days' => (int) $r->late_minutes > 0 ? 1 : 0,
                    'work_minutes' => (int) $r->work_minutes,
                    'late_minutes' => (int) $r->late_minutes,
                    'early_exit_minutes' => (int) $r->early_exit_minutes,
                    'overtime_candidate_minutes' => (int) $r->overtime_candidate_minutes,
                ],
            ];
        }
    }
}
