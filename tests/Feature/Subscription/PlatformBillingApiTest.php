<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Subscription\Models\Invoice;
use App\Domain\Subscription\Models\Payment;
use App\Domain\Subscription\Models\Plan;
use App\Domain\Subscription\Models\Subscription;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function platformBillingAdmin(): User
{
    test()->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['company_id' => null]);
    $role = Role::query()->where('code', 'platform-admin')->whereNull('company_id')->firstOrFail();
    $user->roles()->attach($role->id, ['company_id' => null]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

function platformBillingPlanPayload(string $code, string $name, string $price): array
{
    return [
        'code' => $code,
        'name' => $name,
        'description' => 'Billing API test plan',
        'price' => $price,
        'currency' => 'SAR',
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'status' => 'active',
        'features' => [['key' => 'support', 'value' => 'standard']],
        'limits' => [['key' => 'employees', 'value' => 50]],
    ];
}

it('normalizes currency symbols to ISO codes when creating and updating plans', function () {
    platformBillingAdmin();

    $payload = platformBillingPlanPayload('currency-symbol-plan', 'Currency Symbol Plan', '25.00');
    $payload['currency'] = '$';

    $plan = $this->postJson('/api/platform/plans', $payload)
        ->assertCreated()
        ->assertJsonPath('data.currency', 'USD')
        ->json('data');

    $this->patchJson("/api/platform/plans/{$plan['id']}", ['currency' => 'ر.س'])
        ->assertOk()
        ->assertJsonPath('data.currency', 'SAR');
});

it('issues a cycle invoice and renews only after idempotent partial payments complete it', function () {
    $admin = platformBillingAdmin();
    $company = Company::factory()->create();

    $standard = $this->postJson('/api/platform/plans', platformBillingPlanPayload('e2e-standard', 'E2E Standard', '120.00'))
        ->assertCreated()
        ->assertJsonPath('data.features.0.feature_key', 'support')
        ->assertJsonPath('data.limits.0.limit_value', 50)
        ->json('data');
    $this->getJson('/api/platform/plans?search=e2e-standard')
        ->assertOk()
        ->assertJsonPath('data.0.id', $standard['id']);
    $premium = $this->postJson('/api/platform/plans', platformBillingPlanPayload('e2e-premium', 'E2E Premium', '180.00'))
        ->assertCreated()
        ->json('data');

    $startsAt = now()->startOfSecond();
    $trialEndsAt = $startsAt->copy()->addMonthNoOverflow();
    $subscription = $this->postJson("/api/platform/companies/{$company->id}/subscriptions/trials", [
        'plan_id' => $standard['id'],
        'starts_at' => $startsAt->toIso8601String(),
        'trial_ends_at' => $trialEndsAt->toIso8601String(),
    ])->assertCreated()
        ->assertJsonPath('data.status', 'trial')
        ->json('data');
    $this->getJson("/api/platform/subscriptions/{$subscription['id']}")
        ->assertOk()
        ->assertJsonPath('data.status', 'trial');

    $this->postJson(
        "/api/platform/companies/{$company->id}/subscriptions/{$subscription['id']}/plan-changes",
        ['plan_id' => $premium['id'], 'effective_at' => $trialEndsAt->toIso8601String()],
    )->assertOk()
        ->assertJsonPath('data.pending_plan_id', $premium['id']);

    $invoice = $this->postJson(
        "/api/platform/companies/{$company->id}/subscriptions/{$subscription['id']}/invoices",
        ['due_at' => today()->addDays(7)->toDateString()],
    )->assertCreated()
        ->assertJsonPath('data.billed_plan_id', $premium['id'])
        ->assertJsonPath('data.total', '180.00')
        ->json('data');

    $paymentPath = "/api/platform/companies/{$company->id}/invoices/{$invoice['id']}/payments";
    $partialPayment = ['amount' => '50.00', 'payment_method' => 'manual', 'reference' => 'E2E-PARTIAL'];
    $first = $this->postJson($paymentPath, $partialPayment, ['Idempotency-Key' => 'e2e-partial-payment'])
        ->assertCreated()
        ->assertJsonPath('data.invoice.status', 'partially_paid')
        ->assertJsonPath('data.invoice.amount_paid', '50.00')
        ->json('data.payment');

    $replay = $this->postJson($paymentPath, $partialPayment, ['Idempotency-Key' => 'e2e-partial-payment'])
        ->assertOk()
        ->assertJsonPath('data.payment.id', $first['id'])
        ->assertJsonPath('data.invoice.amount_paid', '50.00');
    expect($replay->json('data.payment'))->not->toHaveKey('idempotency_key');
    expect($invoiceId = $invoice['id'])->not->toBeNull();
    expect(Payment::query()->where('invoice_id', $invoiceId)->count())->toBe(1);

    $this->postJson($paymentPath, [
        'amount' => '130.00',
        'payment_method' => 'manual',
        'reference' => 'E2E-REMAINDER',
    ], ['Idempotency-Key' => 'e2e-final-payment'])
        ->assertCreated()
        ->assertJsonPath('data.invoice.status', 'paid')
        ->assertJsonPath('data.invoice.amount_paid', '180.00');
    $this->getJson('/api/platform/invoices?search='.$invoice['invoice_number'])
        ->assertOk()
        ->assertJsonPath('data.0.status', 'paid')
        ->assertJsonPath('data.0.amount_paid', '180.00');

    $renewed = Subscription::query()->findOrFail($subscription['id']);
    expect((int) $renewed->plan_id)->toBe((int) $premium['id'])
        ->and($renewed->status)->toBe('active')
        ->and($renewed->pending_plan_id)->toBeNull()
        ->and($renewed->current_period_start->equalTo($trialEndsAt))->toBeTrue();

    $this->postJson(
        "/api/platform/companies/{$company->id}/subscriptions/{$subscription['id']}/cancel-at-period-end",
    )->assertOk()
        ->assertJsonPath('data.cancel_at_period_end', true);
    $this->getJson("/api/platform/subscriptions/{$subscription['id']}")
        ->assertOk()
        ->assertJsonPath('data.cancel_at_period_end', true);

    expect($admin->hasPermission('platform.billing.manage'))->toBeTrue();
});

it('aggregates successful platform payments by currency', function () {
    $admin = platformBillingAdmin();
    $company = Company::factory()->create();

    foreach ([
        ['currency' => 'SAR', 'amount' => '85.25'],
        ['currency' => 'USD', 'amount' => '41.10'],
    ] as $index => $paymentData) {
        $plan = Plan::query()->create([
            'code' => 'dashboard-'.$paymentData['currency'],
            'name' => 'Dashboard '.$paymentData['currency'],
            'price' => $paymentData['amount'],
            'currency' => $paymentData['currency'],
            'billing_interval' => 'month',
            'billing_interval_count' => 1,
            'status' => 'active',
        ]);
        $subscription = Subscription::query()->create([
            'company_id' => $company->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
        ]);
        $invoice = Invoice::query()->create([
            'company_id' => $company->id,
            'subscription_id' => $subscription->id,
            'billed_plan_id' => $plan->id,
            'period_start' => now(),
            'period_end' => now()->addMonth(),
            'invoice_number' => 'DASHBOARD-'.$paymentData['currency'],
            'status' => 'paid',
            'currency' => $paymentData['currency'],
            'subtotal' => $paymentData['amount'],
            'total' => $paymentData['amount'],
            'amount_paid' => $paymentData['amount'],
            'paid_at' => now(),
        ]);
        Payment::query()->create([
            'company_id' => $company->id,
            'invoice_id' => $invoice->id,
            'amount' => $paymentData['amount'],
            'currency' => $paymentData['currency'],
            'status' => 'succeeded',
            'payment_method' => 'manual',
            'idempotency_key' => 'dashboard-success-'.$index,
            'paid_at' => now(),
            'recorded_by' => $admin->id,
        ]);
    }

    $usdInvoice = Invoice::query()->where('invoice_number', 'DASHBOARD-USD')->firstOrFail();
    Payment::query()->create([
        'company_id' => $company->id,
        'invoice_id' => $usdInvoice->id,
        'amount' => '900.00',
        'currency' => 'USD',
        'status' => 'failed',
        'payment_method' => 'manual',
        'idempotency_key' => 'dashboard-failed-payment',
    ]);

    $response = $this->getJson('/api/platform/dashboard')
        ->assertOk()
        ->assertJsonPath('data.paid_totals.0.currency', 'SAR')
        ->assertJsonPath('data.paid_totals.1.currency', 'USD');

    expect((float) $response->json('data.paid_totals.0.total'))->toBe(85.25)
        ->and((float) $response->json('data.paid_totals.1.total'))->toBe(41.10);
});

it('denies billing routes to guests and company-scoped users even if their role contains a platform key', function () {
    $this->getJson('/api/platform/plans')->assertUnauthorized();

    test()->seed(DatabaseSeeder::class);
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $permission = Permission::query()->where('key', 'platform.billing.manage')->firstOrFail();
    $companyRole = Role::query()->create([
        'company_id' => $company->id,
        'name' => 'Billing Test Role',
        'code' => 'billing-test-role',
        'status' => 'active',
    ]);
    $companyRole->permissions()->attach($permission->id);
    $user->roles()->attach($companyRole->id, ['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);

    $this->getJson('/api/platform/plans')->assertForbidden();
    $this->postJson('/api/platform/plans', platformBillingPlanPayload('forbidden-plan', 'Forbidden Plan', '1.00'))
        ->assertForbidden();

    expect($user->hasPermission('platform.billing.manage'))->toBeFalse();
});

it('denies billing pages and mutations to a platform identity administrator without billing permission', function () {
    test()->seed(DatabaseSeeder::class);
    $user = User::factory()->create(['company_id' => null]);
    $identityPermission = Permission::query()->where('key', 'platform.identity.manage')->firstOrFail();
    $role = Role::query()->create([
        'company_id' => null,
        'name' => 'Platform Identity Only',
        'code' => 'platform-identity-only',
        'status' => 'active',
    ]);
    $role->permissions()->attach($identityPermission->id);
    $user->roles()->attach($role->id, ['company_id' => null]);
    Sanctum::actingAs($user, ['*']);

    foreach ([
        '/api/platform/dashboard',
        '/api/platform/plans',
        '/api/platform/subscriptions',
        '/api/platform/invoices',
    ] as $path) {
        $this->getJson($path)->assertForbidden();
    }

    $this->postJson('/api/platform/plans', platformBillingPlanPayload(
        'identity-only-forbidden-plan',
        'Identity-only plan',
        '10.00',
    ))->assertForbidden();

    expect($user->hasPermission('platform.identity.manage'))->toBeTrue()
        ->and($user->hasPermission('platform.billing.manage'))->toBeFalse();
    $this->assertDatabaseMissing('plans', ['code' => 'identity-only-forbidden-plan']);
});

it('returns validation errors for invalid billing pagination and plan input', function () {
    platformBillingAdmin();

    $this->getJson('/api/platform/plans?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('per_page');

    $this->postJson('/api/platform/plans', platformBillingPlanPayload('invalid-plan', 'Invalid Plan', '-1.00'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('price');

    $this->assertDatabaseMissing('plans', ['code' => 'invalid-plan']);
});
