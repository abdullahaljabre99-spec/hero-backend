<?php

namespace App\Domain\Lifecycle\Enums;

enum SalaryChangeType: string
{
    case Percentage = 'percentage';
    case Absolute = 'absolute';
}
