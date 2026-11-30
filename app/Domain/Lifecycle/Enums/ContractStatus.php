<?php

namespace App\Domain\Lifecycle\Enums;

/** docs/DATABASE.md §8: old contracts stay as expired/replaced, never deleted. */
enum ContractStatus: string
{
    case Active = 'active';
    case Expired = 'expired';
    case Replaced = 'replaced';
}
