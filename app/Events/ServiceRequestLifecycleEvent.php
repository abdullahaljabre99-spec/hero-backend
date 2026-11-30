<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Raised after a service request transition commits (ADR-9/ADR-46). Carries only
 * identifiers; the listener re-reads state, so a stale event can never leak data.
 */
class ServiceRequestLifecycleEvent implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly string $type, // submitted|review_started|approved|rejected|returned|completed|cancelled
        public readonly int $companyId,
        public readonly int $serviceRequestId,
        public readonly ?int $serviceRequestEventId = null,
        public readonly ?int $actorUserId = null,
    ) {}
}
