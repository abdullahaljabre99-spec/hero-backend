<?php

namespace App\Events;

/**
 * Raised exactly once per NEWLY stored raw movement (never for a duplicate that resolved to an
 * existing row). Carries identifiers only — no payload, no personal data.
 */
final class AttendanceRawMovementRecorded
{
    public function __construct(
        public readonly int $rawMovementId,
        public readonly int $companyId,
        public readonly string $source,
    ) {}
}
