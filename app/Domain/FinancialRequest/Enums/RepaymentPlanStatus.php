<?php

namespace App\Domain\FinancialRequest\Enums;

enum RepaymentPlanStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
