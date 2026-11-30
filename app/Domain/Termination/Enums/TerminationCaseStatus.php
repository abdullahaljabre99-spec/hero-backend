<?php

namespace App\Domain\Termination\Enums;

/**
 * Explicit termination lifecycle (ADR-39). Direct, row-locked transitions
 * (ADR-35 precedent); `workflow_instance_id` stays nullable for later wiring.
 * Settlement review/approval/payment live on FinalSettlementStatus.
 */
enum TerminationCaseStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case InClearance = 'in_clearance';
    case Settlement = 'settlement';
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
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::InClearance, self::Rejected, self::Cancelled],
            self::InClearance => [self::Settlement, self::Cancelled],
            self::Settlement => [self::Closed, self::Rejected, self::Cancelled],
            self::Closed, self::Rejected, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }
}
