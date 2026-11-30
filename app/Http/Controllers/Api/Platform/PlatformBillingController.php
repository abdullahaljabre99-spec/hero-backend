<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Subscription\Models\Invoice;
use App\Domain\Subscription\Models\Payment;
use App\Domain\Subscription\Models\Plan;
use App\Domain\Subscription\Models\Subscription;
use App\Domain\Subscription\Services\InvoiceService;
use App\Domain\Subscription\Services\PaymentService;
use App\Domain\Subscription\Services\SubscriptionLifecycleService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscription\CreateTrialSubscriptionRequest;
use App\Http\Requests\Subscription\IssueInvoiceRequest;
use App\Http\Requests\Subscription\SchedulePlanChangeRequest;
use App\Http\Requests\Subscription\StorePaymentRequest;
use App\Http\Requests\Subscription\StorePlanRequest;
use App\Http\Requests\Subscription\UpdatePlanRequest;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PlatformBillingController extends Controller
{
    public function dashboard(Request $request)
    {
        $this->authorizeBilling($request);

        $subscriptionRenewals = Subscription::query()
            ->with(['company:id,name,code,status', 'plan:id,name,currency,price'])
            ->whereIn('status', ['trial', 'active', 'past_due'])
            ->get()
            ->map(function (Subscription $subscription) {
                $expiry = $subscription->status === 'trial' && $subscription->trial_ends_at
                    ? $subscription->trial_ends_at
                    : $subscription->current_period_end;
                $daysRemaining = $expiry ? max(0, (int) Carbon::now()->startOfDay()->diffInDays($expiry->copy()->startOfDay(), false)) : null;

                return [
                    'id' => $subscription->id,
                    'company_id' => $subscription->company_id,
                    'company_name' => $subscription->company?->name,
                    'company_code' => $subscription->company?->code,
                    'plan_name' => $subscription->plan?->name,
                    'status' => $subscription->status,
                    'expires_at' => $expiry?->toIso8601String(),
                    'days_remaining' => $daysRemaining,
                    'cancel_at_period_end' => $subscription->cancel_at_period_end,
                ];
            })
            ->sortBy(function (array $renewal) {
                return $renewal['expires_at'] ?? '9999-12-31';
            })
            ->take(8)
            ->values();

        return response()->json([
            'data' => [
                'companies' => Company::query()->count(),
                'active_companies' => Company::query()->where('status', 'active')->count(),
                'plans' => Plan::query()->count(),
                'active_subscriptions' => Subscription::query()->whereIn('status', ['active', 'trial'])->count(),
                'past_due_subscriptions' => Subscription::query()->where('status', 'past_due')->count(),
                'open_invoices' => Invoice::query()->whereIn('status', ['open', 'partially_paid', 'overdue'])->count(),
                'subscription_renewals' => $subscriptionRenewals,
                'paid_totals' => Payment::query()
                    ->where('status', 'succeeded')
                    ->select('currency', DB::raw('SUM(amount) as total'))
                    ->groupBy('currency')
                    ->orderBy('currency')
                    ->get(),
            ],
        ]);
    }

    public function plans(Request $request)
    {
        $this->authorizeBilling($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'currency' => ['sometimes', 'string', 'size:3'],
            'billing_interval' => ['sometimes', Rule::in(['day', 'week', 'month', 'year'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return Plan::query()->with(['features', 'limits'])
            ->when(isset($filters['search']), function ($query) use ($filters): void {
                $search = '%'.$filters['search'].'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', $search)
                        ->orWhere('code', 'like', $search)
                        ->orWhere('description', 'like', $search);
                });
            })
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['currency']), fn ($query) => $query->where('currency', strtoupper($filters['currency'])))
            ->when(isset($filters['billing_interval']), fn ($query) => $query->where('billing_interval', $filters['billing_interval']))
            ->orderBy('name')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();
    }

    public function storePlan(StorePlanRequest $request)
    {
        $data = $request->validated();

        $plan = DB::transaction(function () use ($data): Plan {
            $plan = Plan::query()->create(collect($data)->except(['features', 'limits'])->all());

            foreach ($data['features'] ?? [] as $feature) {
                $plan->features()->create([
                    'feature_key' => $feature['key'],
                    'feature_value' => $feature['value'],
                ]);
            }

            foreach ($data['limits'] ?? [] as $limit) {
                $plan->limits()->create([
                    'metric_key' => $limit['key'],
                    'limit_value' => $limit['value'],
                ]);
            }

            return $plan;
        });

        return response()->json(['data' => $plan->load(['features', 'limits'])], 201);
    }

    public function updatePlan(UpdatePlanRequest $request, Plan $plan)
    {
        $data = $request->validated();

        $updatedPlan = DB::transaction(function () use ($data, $plan): Plan {
            $plan->fill(collect($data)->except(['features', 'limits'])->all())->save();

            if (array_key_exists('features', $data)) {
                $plan->features()->delete();
                foreach ($data['features'] as $feature) {
                    $plan->features()->create([
                        'feature_key' => $feature['key'],
                        'feature_value' => $feature['value'],
                    ]);
                }
            }

            if (array_key_exists('limits', $data)) {
                $plan->limits()->delete();
                foreach ($data['limits'] as $limit) {
                    $plan->limits()->create([
                        'metric_key' => $limit['key'],
                        'limit_value' => $limit['value'],
                    ]);
                }
            }

            return $plan->refresh()->load(['features', 'limits']);
        });

        return response()->json(['data' => $updatedPlan]);
    }

    public function subscriptions(Request $request)
    {
        $this->authorizeBilling($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'max:30'],
            'company_id' => ['sometimes', 'integer', 'min:1', 'exists:companies,id'],
            'plan_id' => ['sometimes', 'integer', 'min:1', 'exists:plans,id'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return Subscription::query()
            ->with(['company:id,name,code', 'plan', 'pendingPlan'])
            ->when(isset($filters['search']), function ($query) use ($filters): void {
                $search = '%'.$filters['search'].'%';
                $query->where(function ($query) use ($search): void {
                    $query->whereHas('company', function ($companyQuery) use ($search): void {
                        $companyQuery->where('name', 'like', $search)
                            ->orWhere('code', 'like', $search);
                    })->orWhereHas('plan', function ($planQuery) use ($search): void {
                        $planQuery->where('name', 'like', $search)
                            ->orWhere('code', 'like', $search);
                    });
                });
            })
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['company_id']), fn ($query) => $query->where('company_id', $filters['company_id']))
            ->when(isset($filters['plan_id']), fn ($query) => $query->where('plan_id', $filters['plan_id']))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();
    }

    public function showSubscription(Request $request, Subscription $subscription)
    {
        $this->authorizeBilling($request);

        return response()->json([
            'data' => $subscription->load([
                'company:id,name,code',
                'plan',
                'pendingPlan',
                'events',
                'invoices.lines',
                'invoices.payments',
            ]),
        ]);
    }

    public function invoices(Request $request)
    {
        $this->authorizeBilling($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'max:30'],
            'company_id' => ['sometimes', 'integer', 'min:1', 'exists:companies,id'],
            'subscription_id' => ['sometimes', 'integer', 'min:1', 'exists:subscriptions,id'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return Invoice::query()
            ->with(['company:id,name,code', 'subscription', 'billedPlan', 'lines', 'payments'])
            ->when(isset($filters['search']), function ($query) use ($filters): void {
                $search = '%'.$filters['search'].'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('invoice_number', 'like', $search)
                        ->orWhereHas('company', function ($companyQuery) use ($search): void {
                            $companyQuery->where('name', 'like', $search)
                                ->orWhere('code', 'like', $search);
                        });
                });
            })
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['company_id']), fn ($query) => $query->where('company_id', $filters['company_id']))
            ->when(isset($filters['subscription_id']), fn ($query) => $query->where('subscription_id', $filters['subscription_id']))
            ->when(isset($filters['currency']), fn ($query) => $query->where('currency', strtoupper($filters['currency'])))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();
    }

    public function createTrial(
        CreateTrialSubscriptionRequest $request,
        Company $company,
        SubscriptionLifecycleService $lifecycle,
    ) {
        $data = $request->validated();

        try {
            $subscription = $lifecycle->createTrial(
                $company,
                (int) $data['plan_id'],
                Carbon::parse($data['starts_at']),
                Carbon::parse($data['trial_ends_at']),
                (int) $request->user()->getAuthIdentifier(),
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['subscription' => $exception->getMessage()]);
        }

        return response()->json([
            'data' => $subscription->load(['company:id,name,code', 'plan', 'pendingPlan']),
        ], 201);
    }

    public function issueInvoice(
        IssueInvoiceRequest $request,
        Company $company,
        Subscription $subscription,
        InvoiceService $invoices,
    ) {
        $data = $request->validated();
        $periodStart = Carbon::parse($subscription->current_period_end);
        $plan = Plan::query()->findOrFail($subscription->pending_plan_id ?? $subscription->plan_id);
        $periodEnd = match ($plan->billing_interval) {
            'day' => $periodStart->copy()->addDays($plan->billing_interval_count),
            'week' => $periodStart->copy()->addWeeks($plan->billing_interval_count),
            'month' => $periodStart->copy()->addMonthsNoOverflow($plan->billing_interval_count),
            'year' => $periodStart->copy()->addYearsNoOverflow($plan->billing_interval_count),
        };

        try {
            $invoice = $invoices->issue(
                $company,
                $subscription,
                $periodStart,
                $periodEnd,
                Carbon::parse($data['due_at']),
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['invoice' => $exception->getMessage()]);
        }

        return response()->json([
            'data' => $invoice->load(['billedPlan', 'lines', 'payments']),
        ], 201);
    }

    public function companyInvoices(Request $request, Company $company)
    {
        $this->authorizeBilling($request);

        return $company->invoices()
            ->with(['subscription', 'billedPlan', 'lines', 'payments'])
            ->orderByDesc('id')
            ->paginate(50);
    }

    public function showInvoice(Request $request, Company $company, Invoice $invoice)
    {
        $this->authorizeBilling($request);

        return response()->json([
            'data' => $company->invoices()
                ->with(['subscription', 'billedPlan', 'lines', 'payments'])
                ->whereKey($invoice->getKey())
                ->firstOrFail(),
        ]);
    }

    public function recordPayment(
        StorePaymentRequest $request,
        Company $company,
        Invoice $invoice,
        PaymentService $payments,
    ) {
        $data = $request->validated();
        $scopedInvoice = $company->invoices()->whereKey($invoice->getKey())->firstOrFail();

        try {
            $payment = $payments->recordManualPayment(
                $company,
                $scopedInvoice,
                $request->user(),
                $data['amount'],
                $data['payment_method'],
                $data['reference'] ?? null,
                $data['idempotency_key'],
            );
        } catch (DomainException $exception) {
            if (str_starts_with($exception->getMessage(), 'Idempotency key was already used')) {
                throw new ConflictHttpException($exception->getMessage(), $exception);
            }

            throw ValidationException::withMessages(['payment' => $exception->getMessage()]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['payment' => $exception->getMessage()]);
        }

        $invoice = $scopedInvoice->fresh(['subscription', 'billedPlan', 'lines', 'payments']);

        return response()->json([
            'data' => [
                'payment' => $this->paymentData($payment),
                'invoice' => $invoice,
                'replayed' => ! $payment->wasRecentlyCreated,
            ],
        ], $payment->wasRecentlyCreated ? 201 : 200);
    }

    public function schedulePlanChange(
        SchedulePlanChangeRequest $request,
        Company $company,
        Subscription $subscription,
        SubscriptionLifecycleService $lifecycle,
    ) {
        $data = $request->validated();
        $effectiveAt = Carbon::parse($data['effective_at']);
        $scopedSubscription = $company->subscriptions()->whereKey($subscription->getKey())->firstOrFail();

        if (! $effectiveAt->equalTo($scopedSubscription->current_period_end)) {
            throw ValidationException::withMessages([
                'effective_at' => 'A plan change must take effect at the current period end.',
            ]);
        }

        try {
            $updated = $lifecycle->schedulePlanChange(
                $company,
                (int) $scopedSubscription->getKey(),
                (int) $data['plan_id'],
                $effectiveAt,
                (int) $request->user()->getAuthIdentifier(),
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['subscription' => $exception->getMessage()]);
        }

        return response()->json(['data' => $updated->load(['company:id,name,code', 'plan', 'pendingPlan'])]);
    }

    public function cancelAtPeriodEnd(
        Request $request,
        Company $company,
        Subscription $subscription,
        SubscriptionLifecycleService $lifecycle,
    ) {
        $this->authorizeBilling($request);
        $scopedSubscription = $company->subscriptions()->whereKey($subscription->getKey())->firstOrFail();

        try {
            $updated = $lifecycle->cancelAtPeriodEnd(
                $company,
                (int) $scopedSubscription->getKey(),
                (int) $request->user()->getAuthIdentifier(),
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['subscription' => $exception->getMessage()]);
        }

        return response()->json(['data' => $updated->load(['company:id,name,code', 'plan', 'pendingPlan'])]);
    }

    public function cancelImmediately(
        Request $request,
        Company $company,
        Subscription $subscription,
        SubscriptionLifecycleService $lifecycle,
    ) {
        $this->authorizeBilling($request);
        $scopedSubscription = $company->subscriptions()->whereKey($subscription->getKey())->firstOrFail();

        try {
            $updated = $lifecycle->cancelImmediately(
                $company,
                (int) $scopedSubscription->getKey(),
                (int) $request->user()->getAuthIdentifier(),
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['subscription' => $exception->getMessage()]);
        }

        return response()->json(['data' => $updated->load(['company:id,name,code', 'plan', 'pendingPlan'])]);
    }

    public function resumeScheduledCancellation(
        Request $request,
        Company $company,
        Subscription $subscription,
        SubscriptionLifecycleService $lifecycle,
    ) {
        $this->authorizeBilling($request);
        $scopedSubscription = $company->subscriptions()->whereKey($subscription->getKey())->firstOrFail();

        try {
            $updated = $lifecycle->resumeScheduledSubscription(
                $company,
                (int) $scopedSubscription->getKey(),
                (int) $request->user()->getAuthIdentifier(),
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['subscription' => $exception->getMessage()]);
        }

        return response()->json(['data' => $updated->load(['company:id,name,code', 'plan', 'pendingPlan'])]);
    }

    private function authorizeBilling(Request $request): void
    {
        abort_unless($request->user()?->hasPermission('platform.billing.manage'), 403);
    }

    /**
     * The idempotency key is deliberately excluded from API responses.
     *
     * @return array{id: int|string, amount: string, currency: string, status: string, payment_method: string, reference: string|null, paid_at: string|null}
     */
    private function paymentData(Payment $payment): array
    {
        return [
            'id' => $payment->getKey(),
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'payment_method' => $payment->payment_method,
            'reference' => $payment->reference,
            'paid_at' => $payment->paid_at?->toISOString(),
        ];
    }
}
