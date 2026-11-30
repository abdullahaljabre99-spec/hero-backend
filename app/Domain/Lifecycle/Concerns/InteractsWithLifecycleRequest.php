<?php

namespace App\Domain\Lifecycle\Concerns;

use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;

/**
 * Columns and casts shared by every approval-gated lifecycle operation
 * (salary_change_requests, promotions, transfer_requests). Laravel calls
 * initialize{TraitName}() on model construction.
 */
trait InteractsWithLifecycleRequest
{
    public function initializeInteractsWithLifecycleRequest(): void
    {
        $this->mergeFillable([
            'status', 'workflow_instance_id', 'created_by_user_id', 'submitted_at',
            'decided_by_user_id', 'decided_at', 'decision_reason',
            'executed_by_user_id', 'executed_at', 'cancelled_by_user_id', 'cancelled_at',
        ]);

        $this->mergeCasts([
            'status' => LifecycleRequestStatus::class,
            'effective_date' => 'date',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
            'executed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ]);
    }
}
