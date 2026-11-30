<?php

namespace App\Domain\Payroll\Enums;

/**
 * docs/DATABASE.md §25: "The status machine must distinguish open/
 * review/final approval/closed." Closed is a strict lock; corrections
 * after closure use the retroactive adjustment workflow.
 */
enum PayrollPeriodStatus: string
{
    case Open = 'open';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Closed = 'closed';

    public function isLocked(): bool
    {
        return $this === self::Closed;
    }

    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Open => [self::InReview],
            self::InReview => [self::Open, self::Approved],
            self::Approved => [self::Closed],
            self::Closed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }
}
