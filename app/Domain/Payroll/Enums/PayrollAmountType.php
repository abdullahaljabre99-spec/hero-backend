<?php

namespace App\Domain\Payroll\Enums;

/** docs/DATABASE.md §24 "value or percentage". */
enum PayrollAmountType: string
{
    case Fixed = 'fixed';
    case Percentage = 'percentage';
}
