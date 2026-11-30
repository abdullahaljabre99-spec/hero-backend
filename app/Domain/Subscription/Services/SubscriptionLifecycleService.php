<?php

namespace App\Domain\Subscription\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Subscription\Models\Plan;
use App\Domain\Subscription\Models\Subscription;
use DateTimeInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SubscriptionLifecycleService
{
    private const ACTIVE_STATUSES = ['trial', 'active'];

    private const GRACE_PERIOD_DAYS = 7;

    public function createTrial(
        Company $company,
        int $planId,
        DateTimeInterface $startsAt,
        DateTimeInterface $trialEndsAt,
        ?int $actorUserId = null,
    ): Subscription {
        $starts = Carbon::parse($startsAt);
        $trialEnds = Carbon::parse($trialEndsAt);

        if ($trialEnds->lessThanOrEqualTo($starts)) {
            throw new InvalidArgumentException('A trial must end after it starts.');
        }

        return DB::transaction(function () use ($company, $planId, $starts, $trialEnds, $actorUserId): Subscription {
            $lockedCompany = $this->lockCompany($company);
            $this->lockActivePlan($planId);

            $existing = $lockedCompany->subscriptions()
                ->whereIn('status', self::ACTIVE_STATUSES)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                throw new DomainException('The company already has an active or trial subscription.');
            }

            $subscription = $lockedCompany->subscriptions()->create([
                'plan_id' => $planId,
                'status' => 'trial',
                'starts_at' => $starts,
                'current_period_start' => $starts,
                'current_period_end' => $trialEnds,
                'trial_ends_at' => $trialEnds,
                'grace_period_ends_at' => null,
                'cancel_at_period_end' => false,
            ]);

            $newValues = $this->snapshot($subscription);
            $newValues['starts_at'] = $this->dateValue($subscription->starts_at);
            $newValues['current_period_start'] = $this->dateValue($subscription->current_period_start);
            $newValues['trial_ends_at'] = $this->dateValue($subscription->trial_ends_at);

            $this->recordEvent(
                $subscription,
                'trial_started',
                $actorUserId,
                null,
                $newValues,
            );

            return $subscription;
        });
    }

    public function schedulePlanChange(
        Company $company,
        int $subscriptionId,
        int $newPlanId,
        DateTimeInterface $effectiveAt,
        ?int $actorUserId = null,
    ): Subscription {
        $effective = Carbon::parse($effectiveAt);

        return DB::transaction(function () use ($company, $subscriptionId, $newPlanId, $effective, $actorUserId): Subscription {
            $lockedCompany = $this->lockCompany($company);
            $subscription = $this->lockSubscription($lockedCompany, $subscriptionId);

            $this->assertScheduledPlanPair($subscription);
            $this->assertStatus($subscription, self::ACTIVE_STATUSES, 'schedule a plan change');

            if ($subscription->cancel_at_period_end) {
                throw new DomainException('A subscription scheduled for cancellation cannot change plans.');
            }

            if ($subscription->pending_plan_id !== null) {
                throw new DomainException('The subscription already has an unresolved scheduled plan change.');
            }

            $this->lockActivePlan($newPlanId);

            if ((int) $subscription->plan_id === $newPlanId) {
                throw new DomainException('The requested plan is already the subscription plan.');
            }

            $now = now();
            $periodEnd = Carbon::parse($subscription->current_period_end);
            if ($effective->lessThan($periodEnd) || $effective->lessThanOrEqualTo($now)) {
                throw new InvalidArgumentException('A plan change must be scheduled for a future date no earlier than the current period end.');
            }

            $oldValues = $this->snapshot($subscription);
            $subscription->forceFill([
                'pending_plan_id' => $newPlanId,
                'plan_change_effective_at' => $effective,
            ])->save();

            $this->recordEvent(
                $subscription,
                'plan_change_scheduled',
                $actorUserId,
                $oldValues,
                $this->snapshot($subscription),
            );

            return $subscription;
        });
    }

    public function cancelAtPeriodEnd(
        Company $company,
        int $subscriptionId,
        ?int $actorUserId = null,
    ): Subscription {
        return DB::transaction(function () use ($company, $subscriptionId, $actorUserId): Subscription {
            $lockedCompany = $this->lockCompany($company);
            $subscription = $this->lockSubscription($lockedCompany, $subscriptionId);

            $this->assertScheduledPlanPair($subscription);
            $this->assertStatus($subscription, self::ACTIVE_STATUSES, 'schedule cancellation');

            if ($subscription->cancel_at_period_end) {
                throw new DomainException('Cancellation is already scheduled for this subscription.');
            }

            if (Carbon::parse($subscription->current_period_end)->lessThanOrEqualTo(now())) {
                throw new DomainException('The current subscription period has already ended.');
            }

            $oldValues = $this->snapshot($subscription);
            $subscription->forceFill([
                'cancel_at_period_end' => true,
                'pending_plan_id' => null,
                'plan_change_effective_at' => null,
            ])->save();

            $this->recordEvent(
                $subscription,
                'cancellation_scheduled',
                $actorUserId,
                $oldValues,
                $this->snapshot($subscription),
            );

            return $subscription;
        });
    }

    public function cancelImmediately(
        Company $company,
        int $subscriptionId,
        ?int $actorUserId = null,
    ): Subscription {
        return DB::transaction(function () use ($company, $subscriptionId, $actorUserId): Subscription {
            $lockedCompany = $this->lockCompany($company);
            $subscription = $this->lockSubscription($lockedCompany, $subscriptionId);

            $this->assertStatus($subscription, self::ACTIVE_STATUSES, 'cancel immediately');

            $oldValues = $this->snapshot($subscription);
            $moment = now();
            $subscription->forceFill([
                'status' => 'cancelled',
                'cancel_at_period_end' => false,
                'cancelled_at' => $moment,
                'ended_at' => $moment,
                'pending_plan_id' => null,
                'plan_change_effective_at' => null,
            ])->save();

            $this->recordEvent($subscription, 'subscription_cancelled_immediately', $actorUserId, $oldValues, $this->snapshot($subscription));

            return $subscription;
        });
    }

    public function resumeScheduledSubscription(
        Company $company,
        int $subscriptionId,
        ?int $actorUserId = null,
    ): Subscription {
        return DB::transaction(function () use ($company, $subscriptionId, $actorUserId): Subscription {
            $lockedCompany = $this->lockCompany($company);
            $subscription = $this->lockSubscription($lockedCompany, $subscriptionId);

            $this->assertStatus($subscription, self::ACTIVE_STATUSES, 'resume subscription');

            if (! $subscription->cancel_at_period_end) {
                throw new DomainException('The subscription is not scheduled for cancellation.');
            }

            $oldValues = $this->snapshot($subscription);
            $subscription->forceFill([
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
            ])->save();

            $this->recordEvent($subscription, 'subscription_cancellation_resumed', $actorUserId, $oldValues, $this->snapshot($subscription));

            return $subscription;
        });
    }

    public function applyScheduledPlanChange(
        Company $company,
        int $subscriptionId,
        ?int $actorUserId = null,
        ?DateTimeInterface $asOf = null,
    ): Subscription {
        throw new DomainException(
            'Scheduled plan changes can only be applied by a fully paid subscription renewal.'
        );
    }

    /**
     * Process an ended period only after confirming that it was not renewed.
     * Callers should run this again after the seven-day grace period.
     */
    public function processUnrenewedPeriod(
        Company $company,
        int $subscriptionId,
        ?DateTimeInterface $asOf = null,
    ): Subscription {
        $moment = Carbon::parse($asOf ?? now());

        return DB::transaction(function () use ($company, $subscriptionId, $moment): Subscription {
            $lockedCompany = $this->lockCompany($company);
            $subscription = $this->lockSubscription($lockedCompany, $subscriptionId);

            $this->assertScheduledPlanPair($subscription);

            if (in_array($subscription->status, self::ACTIVE_STATUSES, true)) {
                $periodEnd = Carbon::parse($subscription->current_period_end);
                if ($periodEnd->greaterThan($moment)) {
                    return $subscription;
                }

                $oldValues = $this->snapshot($subscription);

                if ($subscription->cancel_at_period_end) {
                    $subscription->forceFill([
                        'status' => 'cancelled',
                        'cancelled_at' => $periodEnd,
                        'ended_at' => $periodEnd,
                        'pending_plan_id' => null,
                        'plan_change_effective_at' => null,
                    ])->save();

                    $this->recordEvent(
                        $subscription,
                        'subscription_cancelled',
                        null,
                        $oldValues,
                        $this->snapshot($subscription),
                    );

                    return $subscription;
                }

                $gracePeriodEndsAt = $periodEnd->copy()->addDays(self::GRACE_PERIOD_DAYS);
                $subscription->forceFill([
                    'status' => 'past_due',
                    'grace_period_ends_at' => $gracePeriodEndsAt,
                ])->save();

                $this->recordEvent(
                    $subscription,
                    'subscription_past_due',
                    null,
                    $oldValues,
                    $this->snapshot($subscription),
                );
            }

            if ($subscription->status === 'past_due') {
                if ($subscription->grace_period_ends_at === null) {
                    throw new DomainException('A past-due subscription must have a grace-period end date.');
                }

                $gracePeriodEndsAt = Carbon::parse($subscription->grace_period_ends_at);
                if ($gracePeriodEndsAt->greaterThan($moment)) {
                    return $subscription;
                }

                $oldValues = $this->snapshot($subscription);
                $subscription->forceFill([
                    'status' => 'expired',
                    'ended_at' => $gracePeriodEndsAt,
                    'pending_plan_id' => null,
                    'plan_change_effective_at' => null,
                ])->save();

                $this->recordEvent(
                    $subscription,
                    'subscription_expired',
                    null,
                    $oldValues,
                    $this->snapshot($subscription),
                );
            }

            return $subscription;
        });
    }

    private function lockCompany(Company $company): Company
    {
        return Company::query()
            ->lockForUpdate()
            ->findOrFail($company->getKey());
    }

    private function lockSubscription(Company $company, int $subscriptionId): Subscription
    {
        return $company->subscriptions()
            ->whereKey($subscriptionId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lockActivePlan(int $planId): Plan
    {
        $plan = Plan::query()->lockForUpdate()->findOrFail($planId);

        if ($plan->status !== 'active') {
            throw new DomainException('The selected plan is inactive.');
        }

        return $plan;
    }

    /**
     * @param  list<string>  $allowedStatuses
     */
    private function assertStatus(Subscription $subscription, array $allowedStatuses, string $operation): void
    {
        if (! in_array($subscription->status, $allowedStatuses, true)) {
            throw new DomainException(sprintf(
                'Cannot %s while subscription status is "%s".',
                $operation,
                $subscription->status,
            ));
        }
    }

    private function assertScheduledPlanPair(Subscription $subscription): void
    {
        $hasPendingPlan = $subscription->pending_plan_id !== null;
        $hasEffectiveAt = $subscription->plan_change_effective_at !== null;

        if ($hasPendingPlan !== $hasEffectiveAt) {
            throw new DomainException('Scheduled plan data is inconsistent: pending plan and effective date must both be set or both be null.');
        }
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function snapshot(Subscription $subscription): array
    {
        return [
            'plan_id' => $subscription->plan_id === null ? null : (int) $subscription->plan_id,
            'pending_plan_id' => $subscription->pending_plan_id === null ? null : (int) $subscription->pending_plan_id,
            'plan_change_effective_at' => $this->dateValue($subscription->plan_change_effective_at),
            'status' => $subscription->status,
            'current_period_end' => $this->dateValue($subscription->current_period_end),
            'grace_period_ends_at' => $this->dateValue($subscription->grace_period_ends_at),
            'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
            'cancelled_at' => $this->dateValue($subscription->cancelled_at),
            'ended_at' => $this->dateValue($subscription->ended_at),
        ];
    }

    private function dateValue(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toISOString();
    }

    /**
     * @param  array<string, bool|int|string|null>|null  $oldValues
     * @param  array<string, bool|int|string|null>  $newValues
     */
    private function recordEvent(
        Subscription $subscription,
        string $eventType,
        ?int $actorUserId,
        ?array $oldValues,
        array $newValues,
    ): void {
        $subscription->events()->create([
            'event_type' => $eventType,
            'actor_user_id' => $actorUserId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ]);
    }
}
