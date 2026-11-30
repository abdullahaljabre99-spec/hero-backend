<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Subscription\Models\Invoice;
use App\Domain\Subscription\Models\Plan;
use App\Domain\Subscription\Models\Subscription;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function platformBillingListAdmin(): User
{
    test()->seed(DatabaseSeeder::class);

    $user = User::factory()->create(['company_id' => null]);
    $role = \App\Domain\Identity\Models\Role::query()
        ->where('code', 'platform-admin')
        ->whereNull('company_id')
        ->firstOrFail();
    $user->roles()->attach($role->id, ['company_id' => null]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

it('filters and paginates platform company, plan, subscription, and invoice lists', function () {
    platformBillingListAdmin();

    $north = Company::factory()->create(['name' => 'Northwind', 'code' => 'NORTHWIND']);
    $south = Company::factory()->create(['name' => 'Southwind', 'code' => 'SOUTHWIND']);
    $matchingPlan = Plan::query()->create([
        'code' => 'north-plan',
        'name' => 'North Plan',
        'description' => 'Searchable plan',
        'price' => '20.00',
        'currency' => 'SAR',
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'status' => 'active',
    ]);
    $otherPlan = Plan::query()->create([
        'code' => 'south-plan',
        'name' => 'South Plan',
        'description' => null,
        'price' => '30.00',
        'currency' => 'USD',
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'status' => 'inactive',
    ]);
    $secondMatchingPlan = Plan::query()->create([
        'code' => 'north-plan-plus',
        'name' => 'North Plan Plus',
        'description' => null,
        'price' => '40.00',
        'currency' => 'SAR',
        'billing_interval' => 'year',
        'billing_interval_count' => 1,
        'status' => 'active',
    ]);

    $subscriptions = collect([
        [$north, $matchingPlan, 'active'],
        [$south, $otherPlan, 'cancelled'],
        [$north, $otherPlan, 'active'],
    ])->map(fn (array $data) => Subscription::query()->create([
        'company_id' => $data[0]->id,
        'plan_id' => $data[1]->id,
        'status' => $data[2],
        'starts_at' => now(),
        'current_period_start' => now(),
        'current_period_end' => now()->addMonth(),
    ]));

    foreach ($subscriptions as $index => $subscription) {
        Invoice::query()->create([
            'company_id' => $subscription->company_id,
            'subscription_id' => $subscription->id,
            'billed_plan_id' => $subscription->plan_id,
            'period_start' => now(),
            'period_end' => now()->addMonth(),
            'invoice_number' => 'LIST-FILTER-'.$index,
            'status' => $index === 1 ? 'paid' : 'open',
            'currency' => $index === 1 ? 'USD' : 'SAR',
            'subtotal' => '20.00',
            'total' => '20.00',
            'amount_paid' => '0.00',
        ]);
    }

    $this->getJson('/api/companies?search=North&per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.code', 'NORTHWIND');

    $this->getJson('/api/companies?per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $north->id);

    $this->getJson('/api/companies?per_page=1&page=2')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $south->id);

    $this->getJson('/api/platform/plans?search=North&status=active&per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('data.0.code', 'north-plan');

    $this->getJson('/api/platform/plans?search=North&status=active&per_page=1&page=2')
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('data.0.code', 'north-plan-plus');

    $this->getJson('/api/platform/subscriptions?search=North&status=cancelled')
        ->assertOk()
        ->assertJsonPath('total', 0);

    $this->getJson('/api/platform/subscriptions?search=South&status=cancelled&per_page=1')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.status', 'cancelled');

    $this->getJson('/api/platform/subscriptions?company_id='.$north->id.'&per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('current_page', 1)
        ->assertJsonCount(1, 'data');

    $this->getJson('/api/platform/subscriptions?company_id='.$north->id.'&per_page=1&page=2')
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('current_page', 2)
        ->assertJsonCount(1, 'data');

    $this->getJson('/api/platform/invoices?search=LIST-FILTER-1&status=paid&currency=USD')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.invoice_number', 'LIST-FILTER-1');

    $this->getJson('/api/platform/invoices?search=LIST-FILTER&per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonPath('data.0.invoice_number', 'LIST-FILTER-2');

    $this->getJson('/api/platform/invoices?search=LIST-FILTER&per_page=1&page=2')
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonPath('data.0.invoice_number', 'LIST-FILTER-1');

    expect($secondMatchingPlan->id)->not->toBe($matchingPlan->id);
});

it('preserves company scoping while applying list filters', function () {
    $company = Company::factory()->create(['name' => 'Visible match', 'code' => 'VISIBLE']);
    $otherCompany = Company::factory()->create();
    $user = actingUser();
    joinCompany($user, $company);
    grantPermission($user, 'companies.view', $company->id);

    Company::factory()->create(['name' => 'Hidden match', 'code' => 'HIDDEN']);

    $this->getJson('/api/companies?search=match')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $company->id);

    expect($otherCompany->id)->not->toBe($company->id);
});
