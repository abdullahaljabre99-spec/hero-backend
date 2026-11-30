<?php

namespace App\Domain\Workflow\Enums;

enum ApproverResolutionStatus: string
{
    case Unresolved = 'unresolved';
    case Resolved = 'resolved';
    case ResolutionFailed = 'resolution_failed';
}
