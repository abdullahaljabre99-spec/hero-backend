<?php

namespace App\Domain\Lifecycle\Enums;

enum EmployeeDocumentStatus: string
{
    case Active = 'active';
    case Expired = 'expired';
    case Replaced = 'replaced';
}
