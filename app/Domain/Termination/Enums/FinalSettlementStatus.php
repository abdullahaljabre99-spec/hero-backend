<?php

namespace App\Domain\Termination\Enums;

/**
 * calculated -> hr_review -> finance_review -> management_review -> approved
 * -> paid -> closed. A review step may return the settlement to `calculated`
 * (recalculate) or reject it. Closed/rejected/cancelled are immutable.
 */
enum FinalSettlementStatus: string
{
    case Calculated = 'calculated';
    case HrReview = 'hr_review';
    case FinanceReview = 'finance_review';
    case ManagementReview = 'management_review';
    case Approved = 'approved';
    case Paid = 'paid';
    case Closed = 'closed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Closed, self::Rejected, self::Cancelled], true);
    }

    /** @return array<int, self> */
    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Calculated => [self::HrReview, self::Cancelled],
            self::HrReview => [self::FinanceReview, self::Calculated, self::Rejected, self::Cancelled],
            self::FinanceReview => [self::ManagementReview, self::Calculated, self::Rejected, self::Cancelled],
            self::ManagementReview => [self::Approved, self::Calculated, self::Rejected, self::Cancelled],
            self::Approved => [self::Paid, self::Cancelled],
            self::Paid => [self::Closed],
            self::Closed, self::Rejected, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }
}
