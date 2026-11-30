<?php

namespace App\Domain\Leave\Enums;

/**
 * docs/DATABASE.md §21: opening, entitlement, earned, carried, used, reserved,
 * manual adjustment, release of reservation.
 *
 * `available = entitlement + carried + adjustments - used - reserved` (docs/MODULES.md §15).
 * Opening/earned are tracked for the transparent ledger but are folded into
 * entitlement/earned running totals rather than the "available" formula's own
 * terms, matching the formula exactly as documented.
 */
enum LeaveBalanceEntryType: string
{
    case Opening = 'opening';
    case Entitlement = 'entitlement';
    case Earned = 'earned';
    case Carried = 'carried';
    case Used = 'used';
    case Reserved = 'reserved';
    case Released = 'released';
    case Adjustment = 'adjustment';

    /**
     * Whether this entry type is a credit (+available) or debit (-available)
     * when amount_days is stored as an unsigned magnitude by the caller.
     * LeaveBalanceService always stores amount_days already signed, this is
     * documentation of the sign convention used when posting entries.
     */
    public function isCredit(): bool
    {
        return match ($this) {
            self::Used, self::Reserved => false,
            default => true,
        };
    }
}
