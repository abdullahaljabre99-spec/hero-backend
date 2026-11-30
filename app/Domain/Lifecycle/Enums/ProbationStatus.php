<?php

namespace App\Domain\Lifecycle\Enums;

enum ProbationStatus: string
{
    case Active = 'active';
    case Confirmed = 'confirmed';
    case Terminated = 'terminated';
}
