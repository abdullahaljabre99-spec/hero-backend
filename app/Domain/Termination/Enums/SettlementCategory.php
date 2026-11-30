<?php

namespace App\Domain\Termination\Enums;

/** Documented settlement item groups (docs/CLAUDE.md §31). */
final class SettlementCategory
{
    public const DIRECTION_DUE = 'due';

    public const DIRECTION_DEDUCTION = 'deduction';

    public const SALARY = 'salary';

    public const ACCRUED_LEAVE = 'accrued_leave';

    public const OVERTIME = 'overtime';

    public const ALLOWANCE = 'allowance';

    public const INCENTIVE = 'incentive';

    public const COMMISSION = 'commission';

    public const OTHER_DUE = 'other_due';

    public const ADVANCE = 'advance';

    public const LOAN = 'loan';

    public const LIABILITY = 'liability';

    public const ASSET = 'asset';

    public const ABSENCE = 'absence';

    public const PAYROLL_OVERPAYMENT = 'payroll_overpayment';

    public const OTHER_DEDUCTION = 'other_deduction';

    /** @return array<int, string> */
    public static function liabilityCategories(): array
    {
        return [self::ADVANCE, self::LOAN, self::LIABILITY];
    }
}
