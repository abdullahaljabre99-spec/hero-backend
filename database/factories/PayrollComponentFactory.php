<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollComponent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollComponent> */
class PayrollComponentFactory extends Factory
{
    protected $model = PayrollComponent::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => 'Transport Allowance',
            'code' => 'transport_'.$this->faker->unique()->numberBetween(1000, 999999),
            'type' => 'addition',
            'amount_type' => 'fixed',
            'category' => 'allowance',
            'fixed_amount' => 100,
            'percentage_value' => null,
            'calculation_method' => 'fixed_or_percentage_of_base',
            'currency' => null,
            'start_date' => null,
            'end_date' => null,
            'show_on_payslip' => true,
            'affects_gross' => true,
            'affects_net' => true,
            'status' => 'active',
        ];
    }

    public function percentage(float $value = 10): static
    {
        return $this->state(fn () => ['amount_type' => 'percentage', 'fixed_amount' => null, 'percentage_value' => $value]);
    }

    public function deduction(): static
    {
        return $this->state(fn () => ['type' => 'deduction', 'category' => 'other', 'name' => 'Union Fee', 'code' => 'union_fee_'.random_int(1000, 999999)]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => 'inactive']);
    }
}
