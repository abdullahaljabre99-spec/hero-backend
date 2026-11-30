<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollPeriod> */
class PayrollPeriodFactory extends Factory
{
    protected $model = PayrollPeriod::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'period_label' => 'January 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-31',
            'payment_date' => '2026-02-05',
            'currency' => 'USD',
            'status' => 'open',
        ];
    }

    public function inReview(): static
    {
        return $this->state(fn () => ['status' => 'in_review', 'submitted_at' => now()]);
    }

    public function approved(): static
    {
        return $this->state(fn () => ['status' => 'approved', 'approved_at' => now()]);
    }

    public function closed(): static
    {
        return $this->state(fn () => ['status' => 'closed', 'approved_at' => now(), 'closed_at' => now()]);
    }
}
