<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Channel-agnostic domain event for Termination & Final Settlement (ADR-9,
 * ADR-42). Raised after the surrounding transaction commits. No notification
 * delivery infrastructure exists in this codebase yet, so nothing listens by
 * default; a later phase attaches in-app/email/push listeners without
 * touching the producers.
 *
 * Types: termination.submitted, termination.clearance_pending,
 * settlement.ready_for_review, settlement.blocked, settlement.approved,
 * settlement.paid, termination.closed.
 */
class TerminationLifecycleEvent implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly string $type,
        public readonly int $companyId,
        public readonly int $terminationCaseId,
        public readonly ?int $finalSettlementId = null,
        public readonly ?int $actorUserId = null,
    ) {}
}
