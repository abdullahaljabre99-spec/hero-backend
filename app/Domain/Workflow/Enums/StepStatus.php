<?php

namespace App\Domain\Workflow\Enums;

enum StepStatus: string
{
    case Pending = 'pending';
    case Current = 'current';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Returned = 'returned';
    case Skipped = 'skipped';
}
