<?php

namespace App\Domain\Leave\Enums;

/**
 * docs/WORKFLOWS.md §8: submission -> approval chain -> approved/rejected;
 * §8 Cancellation: pending may be cancelled per permission, approved requires
 * formal cancellation. Both end states remain in history (never deleted).
 */
enum LeaveRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    /** Sent back to the requester for correction; the reservation is kept (F-08). */
    case Returned = 'returned';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Rejected, self::Cancelled => true,
            default => false,
        };
    }

    /**
     * Valid next states from the current state. Enforced by
     * LeaveRequestTransitionGuard so invalid transitions are rejected
     * explicitly rather than silently allowed (ARCHITECTURE.md §12).
     */
    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Pending => [self::Approved, self::Rejected, self::Cancelled, self::Returned],
            self::Returned => [self::Pending, self::Cancelled],
            self::Approved => [self::Cancelled],
            self::Rejected, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }
}
