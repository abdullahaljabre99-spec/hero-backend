<?php

namespace App\Domain\Payroll\Enums;

/** docs/DATABASE.md §24 "addition/deduction". */
enum PayrollComponentType: string
{
    case Addition = 'addition';
    case Deduction = 'deduction';
}
