<?php

namespace App\Domain\HrService\Enums;

/**
 * HR service request lifecycle (docs/CLAUDE.md §9 standard states, ADR-44).
 * Save != Submit != Approve != Complete: every step is its own transition.
 */
enum ServiceRequestStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Returned = 'returned';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::UnderReview, self::Cancelled],
            self::UnderReview => [self::Approved, self::Rejected, self::Returned, self::Cancelled],
            self::Returned => [self::Submitted, self::Cancelled],
            self::Approved => [self::Completed],
            self::Rejected, self::Completed, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Rejected, self::Completed, self::Cancelled], true);
    }

    /** The requester may edit the submitted data only while it is a draft or has been returned. */
    public function isEditableByRequester(): bool
    {
        return in_array($this, [self::Draft, self::Returned], true);
    }

    /** The requester may withdraw a request until a decision has been made. */
    public function isCancellableByRequester(): bool
    {
        return in_array($this, [self::Draft, self::Submitted, self::UnderReview, self::Returned], true);
    }
}
