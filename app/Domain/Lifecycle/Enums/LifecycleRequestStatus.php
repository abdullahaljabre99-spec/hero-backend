<?php

namespace App\Domain\Lifecycle\Enums;

/**
 * Closed lifecycle shared by salary change requests, promotions and
 * transfer requests (docs/CLAUDE.md §43: Save != Submit, Submit != Approve,
 * Approve != Execute, Cancel != Delete). Direct status transitions, ADR-35
 * (mirrors ADR-19/29/32).
 */
enum LifecycleRequestStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Executed = 'executed';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Rejected, self::Cancelled, self::Executed], true);
    }

    /**
     * @return array<int, self>
     */
    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::Executed, self::Cancelled],
            self::Rejected, self::Cancelled, self::Executed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }

    /**
     * Statuses that still represent an in-flight (not yet final) operation,
     * used for duplicate-open protection.
     *
     * @return array<int, string>
     */
    public static function openValues(): array
    {
        return [self::Draft->value, self::Submitted->value, self::Approved->value];
    }
}
