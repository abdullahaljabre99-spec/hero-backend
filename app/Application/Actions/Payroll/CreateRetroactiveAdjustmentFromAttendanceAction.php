<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Payroll\Services\PayrollSettingService;
use App\Domain\Payroll\Support\Money;

/**
 * ADR-29 Attendance integration boundary. Called after a daily attendance
 * recalculation. It only produces arrears when ALL of these hold:
 *  - the day belongs to a CLOSED payroll period of the same company;
 *  - the day's absence status actually changed (the only attendance
 *    financial effect Phase 9 currently implements is the
 *    `absent` day-rate deduction — no other transition is priced, and
 *    none is invented here);
 *  - the closed payroll has a record for the employee (so the day rate
 *    can be derived the same way Phase 9 derived it).
 * Otherwise it returns null. The closed payroll is never modified.
 */
class CreateRetroactiveAdjustmentFromAttendanceAction
{
    public function __construct(
        private readonly CreateRetroactiveAdjustmentAction $createAction,
        private readonly PayrollSettingService $settingService,
    ) {}

    public function execute(
        Employee $employee,
        string $date,
        ?string $previousDayStatus,
        string $newDayStatus,
        int $actingUserId,
        ?int $correctionId = null,
    ): ?RetroactiveAdjustment {
        $wasAbsent = $previousDayStatus === AttendanceDailyResult::STATUS_ABSENT;
        $isAbsent = $newDayStatus === AttendanceDailyResult::STATUS_ABSENT;

        if ($wasAbsent === $isAbsent) {
            return null;
        }

        $period = PayrollPeriod::forCompany($employee->company_id)
            ->where('status', PayrollPeriodStatus::Closed->value)
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->first();

        if ($period === null) {
            return null;
        }

        $record = PayrollEmployeeRecord::forCompany($employee->company_id)
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->first();

        if ($record === null) {
            return null;
        }

        $settings = $this->settingService->forCompany($employee->company_id);
        $dailyRate = Money::round(Money::div((string) $record->base_salary_amount, max(1, (int) $settings->standard_month_days)));

        if (Money::compare($dailyRate, 0) <= 0) {
            return null;
        }

        $direction = $isAbsent ? RetroactiveAdjustment::DIRECTION_DEDUCTION : RetroactiveAdjustment::DIRECTION_ADDITION;

        $explanation = sprintf(
            'Attendance for %s changed from "%s" to "%s" after payroll period "%s" was closed; one day at the period daily rate (%s %s) is %s.',
            $date,
            $previousDayStatus ?? 'no record',
            $newDayStatus,
            $period->period_label,
            $dailyRate,
            $period->currency,
            $isAbsent ? 'deducted' : 'refunded'
        );

        return $this->createAction->execute(
            $employee,
            $period,
            $dailyRate,
            $direction,
            $period->currency,
            $explanation,
            $correctionId !== null ? CreateRetroactiveAdjustmentAction::SOURCE_ATTENDANCE_CORRECTION : 'attendance_recalculation',
            $correctionId,
            $actingUserId,
        );
    }
}
