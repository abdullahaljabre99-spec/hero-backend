<?php

namespace App\Domain\Overtime\Enums;

/**
 * docs/WORKFLOWS.md §11 "Overtime states" (assignment-level subset):
 * draft, pending HR, rejected, approved, returned, cancelled. "in
 * progress"/"pending calculation"/etc. describe the OvertimeResult side
 * once work has actually happened (see OvertimeResultStatus) — kept
 * separate exactly as docs/DATABASE.md §23 splits overtime_assignments
 * from overtime_results.
 */
enum OvertimeAssignmentStatus: string
{
    case Draft = 'draft';
    case PendingHr = 'pending_hr';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Rejected, self::Cancelled => true,
            default => false,
        };
    }

    /**
     * Valid next states from the current state. Enforced by every
     * Overtime assignment action so invalid transitions are rejected
     * explicitly rather than silently allowed (ARCHITECTURE.md §12).
     */
    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Draft => [self::PendingHr, self::Cancelled],
            self::PendingHr => [self::Approved, self::Rejected, self::Returned, self::Cancelled],
            self::Returned => [self::PendingHr, self::Cancelled],
            self::Approved => [self::Cancelled],
            self::Rejected, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }
}
