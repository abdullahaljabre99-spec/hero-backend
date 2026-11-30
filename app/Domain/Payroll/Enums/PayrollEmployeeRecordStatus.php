<?php

namespace App\Domain\Payroll\Enums;

/**
 * docs/DATABASE.md §26 lists "status" as a conceptual field with no
 * enumerated value list. This phase keeps it to the minimum needed to
 * represent the calculation lifecycle; final lock/payment state is
 * owned by the parent PayrollPeriod (see PayrollLockService) rather
 * than duplicated here, to avoid two fields that could drift out of
 * sync.
 */
enum PayrollEmployeeRecordStatus: string
{
    case Pending = 'pending';
    case Calculated = 'calculated';
    case Approved = 'approved';
}
