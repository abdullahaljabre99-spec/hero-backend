<?php

namespace App\Domain\Payroll\Enums;

/**
 * docs/DECISIONS.md ADR-29: the minimal, technically-necessary lifecycle
 * for a retroactive adjustment — direct status transitions (mirroring
 * ADR-19's leave_requests/overtime_assignments precedent), not a
 * WorkflowInstance, for the same reason: no ApproverResolver exists.
 *
 * - Pending: created, no eligible next-open payroll period found yet.
 * - Assigned: a next-open payroll period has been resolved
 *   (target_open_period_id set) but the adjustment has not yet been
 *   written into that period's payroll lines.
 * - Applied: written into the target period's payroll lines
 *   (applied_at set). Terminal — never re-applied (duplicate-application
 *   guard, docs/DECISIONS.md ADR-29).
 */
enum RetroactiveAdjustmentStatus: string
{
    case Pending = 'pending';
    case Assigned = 'assigned';
    case Applied = 'applied';

    public function isTerminal(): bool
    {
        return $this === self::Applied;
    }

    public function allowedNextStates(): array
    {
        return match ($this) {
            self::Pending => [self::Assigned],
            self::Assigned => [self::Applied],
            self::Applied => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNextStates(), true);
    }
}
