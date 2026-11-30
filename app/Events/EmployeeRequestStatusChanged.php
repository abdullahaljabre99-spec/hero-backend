<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A request owned by an employee (leave, financial request, attendance
 * correction, overtime assignment) changed status. Raised from the model layer
 * so every code path that moves the status is covered, without touching the
 * Phase 6-11 actions (ADR-46).
 */
class EmployeeRequestStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly string $requestType, // leave|financial_request|attendance_correction|overtime_assignment
        public readonly int $companyId,
        public readonly int $requestId,
        public readonly int $employeeId,
        public readonly string $fromStatus,
        public readonly string $toStatus,
        public readonly string $eventUuid,
    ) {}
}
