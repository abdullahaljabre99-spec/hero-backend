<?php

namespace App\Domain\HrService\Enums;

enum AttachmentPolicy: string
{
    case None = 'none';
    case Optional = 'optional';
    case Required = 'required';
}
