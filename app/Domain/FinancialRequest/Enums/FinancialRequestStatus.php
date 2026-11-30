<?php

namespace App\Domain\FinancialRequest\Enums;

/**
 * docs/CLAUDE.md §26 / docs/WORKFLOWS.md §12. Direct status transitions
 * (ADR-32, mirroring ADR-19/29): no ApproverResolver exists, so review
 * and approval are not driven through WorkflowInstance.
 */
enum FinancialRequestStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case PendingDisbursement = 'pending_disbursement';
    case Disbursed = 'disbursed';
    case Repayment = 'repayment';
    case Overdue = 'overdue';
    case PartiallyPaid = 'partially_paid';
    case FullyPaid = 'fully_paid';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Rejected, self::FullyPaid, self::Cancelled], true);
    }

    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::UnderReview, self::Cancelled],
            self::UnderReview => [self::PendingApproval, self::Rejected, self::Cancelled],
            self::PendingApproval => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::PendingDisbursement, self::Cancelled],
            self::PendingDisbursement => [self::Disbursed],
            self::Disbursed => [self::Repayment],
            self::Repayment => [self::PartiallyPaid, self::Overdue, self::FullyPaid],
            self::PartiallyPaid => [self::Repayment, self::Overdue, self::FullyPaid],
            self::Overdue => [self::Repayment, self::PartiallyPaid, self::FullyPaid],
            self::Rejected, self::FullyPaid, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }
}
