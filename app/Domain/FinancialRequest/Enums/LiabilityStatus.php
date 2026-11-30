<?php

namespace App\Domain\FinancialRequest\Enums;

/** docs/DATABASE.md §32 example statuses: Active, Closed, Overdue, Partially Paid. */
enum LiabilityStatus: string
{
    case Active = 'active';
    case PartiallyPaid = 'partially_paid';
    case Overdue = 'overdue';
    case Closed = 'closed';
}
