<?php

namespace App\Domain\Overtime\Enums;

/**
 * docs/WORKFLOWS.md §11 "Overtime states" (result/calculation-level
 * subset): pending calculation, pending hours approval, approved for
 * payroll, plus the documented exception outcomes ("no sufficient punch
 * evidence means overtime cannot normally be approved" ->
 * insufficient_evidence; hours-approval decision can also reject ->
 * rejected).
 *
 * `paid` / `closed` are lifecycle states written by Payroll (Phase 9).
 * They are intentionally not part of Overtime's own transition rules.
 */
enum OvertimeResultStatus: string
{
    case PendingCalculation = 'pending_calculation';
    case InsufficientEvidence = 'insufficient_evidence';
    case PendingHoursApproval = 'pending_hours_approval';
    case Rejected = 'rejected';
    case ApprovedForPayroll = 'approved_for_payroll';
    case Paid = 'paid';
    case Closed = 'closed';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Rejected, self::ApprovedForPayroll => true,
            default => false,
        };
    }

    /**
     * Governs the Hours Approval DECISION only (ApproveOvertimeHoursAction
     * / RejectOvertimeHoursAction) — a human decision may only be made
     * from `pending_hours_approval`. Recalculation
     * (CalculateOvertimeResultAction) is governed separately by
     * {@see self::isTerminal()}, since refreshing evidence is not itself
     * a decision and may freely move between the three non-terminal
     * states below.
     */
    public function allowedNextStates(): array
    {
        return match ($this) {
            self::PendingHoursApproval => [self::ApprovedForPayroll, self::Rejected],
            self::PendingCalculation,
            self::InsufficientEvidence,
            self::Rejected,
            self::ApprovedForPayroll,
            self::Paid,
            self::Closed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::PendingCalculation => (
                $target === self::InsufficientEvidence
                || $target === self::PendingHoursApproval
            ),

            self::InsufficientEvidence => $target === self::PendingHoursApproval,

            self::PendingHoursApproval => (
                $target === self::ApprovedForPayroll
                || $target === self::Rejected
            ),

            self::ApprovedForPayroll,
            self::Rejected,
            self::Paid,
            self::Closed => false,
        };
    }
}
