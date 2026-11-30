<?php

namespace App\Domain\Workflow\Approval;

use App\Domain\Workflow\Enums\ApproverResolutionStatus;

/**
 * Immutable result of attempting to resolve an approver for a workflow
 * instance step. resolvedUserId is null unless status is Resolved.
 */
final class ApproverResolution
{
    private function __construct(
        public readonly ApproverResolutionStatus $status,
        public readonly ?int $resolvedUserId,
        public readonly ?string $error,
    ) {}

    public static function resolved(int $userId): self
    {
        return new self(ApproverResolutionStatus::Resolved, $userId, null);
    }

    public static function unresolved(?string $reason = null): self
    {
        return new self(ApproverResolutionStatus::Unresolved, null, $reason);
    }

    public static function failed(string $error): self
    {
        return new self(ApproverResolutionStatus::ResolutionFailed, null, $error);
    }
}
