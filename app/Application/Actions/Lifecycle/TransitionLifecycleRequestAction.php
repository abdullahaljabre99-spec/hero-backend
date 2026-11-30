<?php

namespace App\Application\Actions\Lifecycle;

use App\Domain\Lifecycle\Enums\LifecycleRequestStatus;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The single state machine for salary change requests, promotions and
 * transfer requests (ADR-35). Every transition re-reads the row under a
 * lock, so two concurrent approvals/executions cannot both succeed, and an
 * invalid or skipped transition is always rejected server-side.
 * Execution is NOT a transition here: each module's Execute action owns it
 * (Approve != Execute).
 */
class TransitionLifecycleRequestAction
{
    /**
     * @template T of Model
     *
     * @param  T  $request
     * @return T
     *
     * @throws LifecycleException
     */
    public function execute(Model $request, LifecycleRequestStatus $target, int $userId, ?string $reason = null): Model
    {
        return DB::transaction(function () use ($request, $target, $userId, $reason) {
            $locked = $request::withoutGlobalScopes()
                ->where('company_id', $request->company_id)
                ->lockForUpdate()
                ->findOrFail($request->getKey());

            /** @var LifecycleRequestStatus $current */
            $current = $locked->status;

            if ($target === LifecycleRequestStatus::Executed || ! $current->canTransitionTo($target)) {
                throw LifecycleException::invalidTransition($current->value, $target->value);
            }

            $now = now();
            $attributes = ['status' => $target];

            switch ($target) {
                case LifecycleRequestStatus::Submitted:
                    $attributes['submitted_at'] = $now;
                    break;
                case LifecycleRequestStatus::Approved:
                case LifecycleRequestStatus::Rejected:
                    $attributes += ['decided_by_user_id' => $userId, 'decided_at' => $now, 'decision_reason' => $reason];
                    break;
                case LifecycleRequestStatus::Cancelled:
                    $attributes += ['cancelled_by_user_id' => $userId, 'cancelled_at' => $now];
                    break;
                default:
                    break;
            }

            $locked->update($attributes);

            return $locked->fresh();
        });
    }
}
