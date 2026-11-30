<?php

namespace App\Domain\Performance\Enums;

/**
 * New evaluations use the shared workflow engine after the optional self-assessment. Legacy stage
 * statuses remain so records opened before that integration retain their persisted state.
 */
enum PerformanceEvaluationStatus: string
{
    case AwaitingSelfAssessment = 'awaiting_self_assessment';
    case AwaitingWorkflow = 'awaiting_workflow';
    // Retained for evaluations that were already in flight before shared-workflow integration.
    case AwaitingManager = 'awaiting_manager';
    case AwaitingHr = 'awaiting_hr';
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case Closed = 'closed';

    /** The scoring stage that is performed while in this status, or null. */
    public function stage(): ?string
    {
        return match ($this) {
            self::AwaitingSelfAssessment => 'self',
            self::AwaitingWorkflow => null,
            self::AwaitingManager => 'manager',
            self::AwaitingHr => 'hr',
            default => null,
        };
    }

    public function next(): ?self
    {
        return match ($this) {
            self::AwaitingSelfAssessment => self::AwaitingManager,
            self::AwaitingWorkflow => null,
            self::AwaitingManager => self::AwaitingHr,
            self::AwaitingHr => self::AwaitingApproval,
            self::AwaitingApproval => self::Approved,
            self::Approved => self::Closed,
            self::Rejected, self::Returned, self::Cancelled, self::Closed => null,
        };
    }
}
