<?php

namespace App\Domain\Subscription\Services;

use App\Domain\Company\Models\Company;
use App\Domain\Subscription\Models\Invoice;
use App\Domain\Subscription\Models\Plan;
use App\Domain\Subscription\Models\Subscription;
use DateTimeInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class InvoiceService
{
    public function issue(
        Company $company,
        Subscription $subscription,
        DateTimeInterface $periodStart,
        DateTimeInterface $periodEnd,
        DateTimeInterface $dueAt,
    ): Invoice {
        $start = Carbon::parse($periodStart);
        $end = Carbon::parse($periodEnd);
        $due = Carbon::parse($dueAt);

        if ($end->lessThanOrEqualTo($start)) {
            throw new InvalidArgumentException('Invoice period_end must be after period_start.');
        }

        return DB::transaction(function () use ($company, $subscription, $start, $end, $due): Invoice {
            $lockedCompany = Company::query()
                ->lockForUpdate()
                ->findOrFail($company->getKey());

            $lockedSubscription = $lockedCompany->subscriptions()
                ->whereKey($subscription->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSubscription->cancel_at_period_end) {
                throw new DomainException('Cannot issue an invoice for a subscription scheduled to cancel.');
            }

            $unpaidInvoice = $lockedSubscription->invoices()
                ->whereIn('status', ['open', 'partially_paid', 'overdue'])
                ->exists();

            if ($unpaidInvoice) {
                throw new DomainException('يجب إكمال الفاتورة الحالية قبل إصدار فاتورة جديدة.');
            }

            $hasPendingPlan = $lockedSubscription->pending_plan_id !== null;
            $hasEffectiveAt = $lockedSubscription->plan_change_effective_at !== null;

            if ($hasPendingPlan !== $hasEffectiveAt) {
                throw new DomainException('Scheduled plan change data is incomplete.');
            }

            if ($hasPendingPlan && ! $lockedSubscription->plan_change_effective_at->equalTo($start)) {
                throw new DomainException(
                    'Scheduled plan change effective time must exactly match the invoice period start.'
                );
            }

            $billedPlanId = $hasPendingPlan
                ? $lockedSubscription->pending_plan_id
                : $lockedSubscription->plan_id;
            $plan = Plan::query()
                ->lockForUpdate()
                ->findOrFail($billedPlanId);

            $duplicateExists = $lockedSubscription->invoices()
                ->where('period_start', $start)
                ->where('period_end', $end)
                ->exists();

            if ($duplicateExists) {
                throw new DomainException('An invoice already exists for this subscription period.');
            }

            $price = $plan->price;
            $invoice = $lockedSubscription->invoices()->create([
                'company_id' => $lockedCompany->getKey(),
                'billed_plan_id' => $plan->getKey(),
                'period_start' => $start,
                'period_end' => $end,
                'invoice_number' => (string) Str::uuid(),
                'status' => 'open',
                'currency' => $plan->currency,
                'subtotal' => $price,
                'total' => $price,
                'amount_paid' => '0.00',
                'issued_at' => now(),
                'due_at' => $due,
            ]);

            $invoice->lines()->create([
                'description' => sprintf(
                    'Subscription plan %s (%s), %s to %s',
                    $plan->name,
                    $plan->code,
                    $start->toDateTimeString(),
                    $end->toDateTimeString(),
                ),
                'quantity' => '1.0000',
                'unit_price' => $price,
                'line_total' => $price,
            ]);

            return $invoice;
        });
    }
}
