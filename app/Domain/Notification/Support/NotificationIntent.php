<?php

namespace App\Domain\Notification\Support;

/**
 * A channel-agnostic statement that "something happened that these users should
 * know about" (ADR-9 / docs/ARCHITECTURE.md §26A). Domain code raises an intent;
 * it never knows how (or whether) it is delivered.
 */
final class NotificationIntent
{
    public function __construct(
        public readonly int $companyId,
        public readonly string $eventType,
        public readonly string $title,
        public readonly ?string $body = null,
        public readonly ?string $sourceType = null,
        public readonly ?int $sourceId = null,
        public readonly ?string $dedupeKey = null,
    ) {}
}
