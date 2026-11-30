<?php

namespace App\Domain\Lifecycle\Services;

use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Single pre-flight check for executing any approval-gated lifecycle
 * operation (Approve != Execute, docs/CLAUDE.md §43). The caller must pass
 * a row it has already locked with lockForUpdate().
 */
class LifecycleExecutionGuard
{
    /**
     * @throws LifecycleException
     */
    public function assertExecutable(Model $lockedRequest): void
    {
        /** @var LifecycleRequestStatus $status */
        $status = $lockedRequest->status;

        if ($status === LifecycleRequestStatus::Executed) {
            throw LifecycleException::alreadyExecuted();
        }

        if ($status === LifecycleRequestStatus::Rejected || $status === LifecycleRequestStatus::Cancelled) {
            throw LifecycleException::invalidTransition($status->value, LifecycleRequestStatus::Executed->value);
        }

        if ($status !== LifecycleRequestStatus::Approved) {
            throw LifecycleException::notApproved();
        }

        $effective = CarbonImmutable::parse($lockedRequest->effective_date)->startOfDay();

        if ($effective->greaterThan(CarbonImmutable::today())) {
            throw LifecycleException::effectiveDateNotReached($effective->toDateString());
        }
    }
}
