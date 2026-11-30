<?php

namespace App\Domain\HrService\Enums;

enum ServiceFieldType: string
{
    case String = 'string';
    case Text = 'text';
    case Number = 'number';
    case Integer = 'integer';
    case Date = 'date';
    case Boolean = 'boolean';
    case Select = 'select';
}
