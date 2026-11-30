<?php

namespace App\Domain\Subscription\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Subscription\Models\Invoice;
use App\Domain\Subscription\Models\Payment;
use App\Domain\Subscription\Models\Plan;
use App\Domain\Subscription\Models\Subscription;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SubscriptionRenewalService
{
    public function renew(Company $company, Invoice $invoice, Payment $payment): Subscription
    {
        return DB::transaction(function () use ($company, $invoice, $payment): Subscription {
            if (! $company->exists || $company->getKey() === null) {
                throw new DomainException('A persisted company is required to renew a subscription.');
            }

            $lockedInvoice = $company->invoices()
                ->whereKey($invoice->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $subscription = $company->subscriptions()
                ->whereKey($lockedInvoice->subscription_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((string) $lockedInvoice->company_id !== (string) $company->getKey()
                || (string) $subscription->company_id !== (string) $company->getKey()
                || (string) $lockedInvoice->subscription_id !== (string) $subscription->getKey()) {
                throw new DomainException('The invoice, subscription, and company do not belong together.');
            }

            $lockedPayment = $lockedInvoice->payments()
                ->where('company_id', $company->getKey())
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->status !== 'succeeded'
                || (string) $lockedPayment->invoice_id !== (string) $lockedInvoice->getKey()
                || (string) $lockedPayment->company_id !== (string) $company->getKey()
                || (string) $lockedPayment->currency !== (string) $lockedInvoice->currency) {
                throw new DomainException('A successful payment belonging to this invoice is required.');
            }

            $totalMinor = $this->toMinorUnits((string) $lockedInvoice->total, 'invoice total');
            $paidMinor = $this->toMinorUnits((string) $lockedInvoice->amount_paid, 'invoice amount paid');
            $paymentMinor = $this->toMinorUnits((string) $lockedPayment->amount, 'payment amount');

            if ($lockedInvoice->status !== 'paid' || $paidMinor !== $totalMinor) {
                throw new DomainException('A subscription can only be renewed by a fully paid invoice.');
            }

            if ($totalMinor <= 0 || $paymentMinor <= 0 || $paymentMinor > $paidMinor
                || $paidMinor - $paymentMinor >= $totalMinor) {
                throw new DomainException('The payment did not complete this invoice.');
            }

            if ($subscription->cancel_at_period_end) {
                throw new DomainException('A subscription scheduled to cancel cannot be renewed.');
            }

            $periodStart = $lockedInvoice->period_start;
            $periodEnd = $lockedInvoice->period_end;
            $currentPeriodEnd = $subscription->current_period_end;

            if ($periodStart === null || $periodEnd === null || $currentPeriodEnd === null) {
                return $subscription;
            }

            if (! Carbon::parse($periodStart)->equalTo(Carbon::parse($currentPeriodEnd))
                || Carbon::parse($periodEnd)->lessThanOrEqualTo(Carbon::parse($periodStart))) {
                return $subscription;
            }

            if (! in_array($subscription->status, ['active', 'trial', 'past_due'], true)) {
                throw new DomainException(sprintf(
                    'Cannot renew a subscription with status "%s".',
                    $subscription->status,
                ));
            }

            if ($subscription->status === 'trial'
                && ($subscription->trial_ends_at === null
                    || ! Carbon::parse($periodStart)->equalTo(Carbon::parse($subscription->trial_ends_at)))) {
                throw new DomainException('A trial subscription can only renew from its trial end date.');
            }

            if ($subscription->status === 'past_due'
                && ($subscription->grace_period_ends_at === null
                    || Carbon::now()->greaterThan(Carbon::parse($subscription->grace_period_ends_at)))) {
                throw new DomainException('A past-due subscription can only renew within its grace period.');
            }

            $hasPendingPlan = $subscription->pending_plan_id !== null;
            $hasEffectiveAt = $subscription->plan_change_effective_at !== null;
            if ($hasPendingPlan !== $hasEffectiveAt) {
                throw new DomainException('Scheduled plan change data is incomplete.');
            }

            $previousPlanId = (int) $subscription->plan_id;
            if ($hasPendingPlan) {
                if ((string) $lockedInvoice->billed_plan_id !== (string) $subscription->pending_plan_id
                    || ! Carbon::parse($subscription->plan_change_effective_at)->equalTo(Carbon::parse($periodStart))) {
                    throw new DomainException('The invoice does not match the scheduled plan change.');
                }
            } elseif ($lockedInvoice->billed_plan_id === null
                || (string) $lockedInvoice->billed_plan_id !== (string) $subscription->plan_id) {
                throw new DomainException('The invoice plan does not match the subscription plan.');
            }

            $newPlanId = (int) $lockedInvoice->billed_plan_id;
            Plan::query()->lockForUpdate()->findOrFail($newPlanId);

            $oldPeriodStart = Carbon::parse($subscription->current_period_start);
            $oldPeriodEnd = Carbon::parse($subscription->current_period_end);
            $oldStatus = $subscription->status;

            $subscription->forceFill([
                'plan_id' => $newPlanId,
                'pending_plan_id' => null,
                'plan_change_effective_at' => null,
                'status' => 'active',
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
                'trial_ends_at' => null,
                'grace_period_ends_at' => null,
            ])->save();

            $subscription->events()->create([
                'event_type' => 'subscription_renewed',
                'actor_user_id' => $lockedPayment->recorded_by,
                'old_values' => [
                    'plan_id' => $previousPlanId,
                    'status' => $oldStatus,
                    'current_period_start' => $oldPeriodStart->toISOString(),
                    'current_period_end' => $oldPeriodEnd->toISOString(),
                ],
                'new_values' => [
                    'invoice_id' => (int) $lockedInvoice->getKey(),
                    'payment_id' => (int) $lockedPayment->getKey(),
                    'previous_plan_id' => $previousPlanId,
                    'new_plan_id' => $newPlanId,
                    'old_period' => [
                        'start' => $oldPeriodStart->toISOString(),
                        'end' => $oldPeriodEnd->toISOString(),
                    ],
                    'new_period' => [
                        'start' => Carbon::parse($periodStart)->toISOString(),
                        'end' => Carbon::parse($periodEnd)->toISOString(),
                    ],
                    'status' => 'active',
                ],
            ]);

            return $subscription;
        });
    }

    private function toMinorUnits(string $amount, string $field): int
    {
        $amount = trim($amount);

        if (! preg_match('/\A\d+(?:\.\d{1,2})?\z/', $amount)) {
            throw new DomainException(sprintf('The %s is not a valid monetary amount.', $field));
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';

        if (strlen($whole) > 12) {
            throw new DomainException(sprintf('The %s exceeds the supported precision.', $field));
        }

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }
}
