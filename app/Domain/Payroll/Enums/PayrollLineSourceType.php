<?php

namespace App\Domain\Payroll\Enums;

/**
 * Deliberately a plain string-constant holder, not a backed enum: per
 * docs/DECISIONS.md ADR-27, `payroll_lines.source_type` must stay open
 * to values this phase does not produce (a future Phase 10
 * `retroactive_adjustment` or Phase 11 `loan_repayment`) without a
 * schema/enum migration. These constants are simply the values THIS
 * phase actually writes.
 */
final class PayrollLineSourceType
{
    public const BASE_SALARY = 'base_salary';

    public const PAYROLL_COMPONENT = 'payroll_component';

    public const ATTENDANCE_ABSENCE = 'attendance_absence';

    public const ATTENDANCE_LATE = 'attendance_late';
    public const ATTENDANCE_EARLY_EXIT = 'attendance_early_exit';

    public const LEAVE_DEDUCTION = 'leave_deduction';

    public const OVERTIME = 'overtime';

    public const MANUAL_ADJUSTMENT = 'manual_adjustment';

    /** Phase 10 (ADR-29): a retroactive adjustment applied into an open period. */
    public const RETROACTIVE_ADJUSTMENT = 'retroactive_adjustment';

    /** Phase 11 (ADR-34): a repayment installment deducted through payroll. */
    public const LOAN_REPAYMENT = 'loan_repayment';

    public const ALL = [
        self::BASE_SALARY,
        self::PAYROLL_COMPONENT,
        self::ATTENDANCE_ABSENCE,
        self::ATTENDANCE_LATE,
        self::ATTENDANCE_EARLY_EXIT,
        self::LEAVE_DEDUCTION,
        self::OVERTIME,
        self::MANUAL_ADJUSTMENT,
        self::RETROACTIVE_ADJUSTMENT,
        self::LOAN_REPAYMENT,
    ];
}
