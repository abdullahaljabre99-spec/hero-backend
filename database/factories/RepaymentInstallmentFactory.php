<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\RepaymentInstallment;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RepaymentInstallment> */
class RepaymentInstallmentFactory extends Factory
{
    protected $model = RepaymentInstallment::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'repayment_plan_id' => RepaymentPlan::factory(),
            'sequence' => 1,
            'due_date' => now()->addMonth()->toDateString(),
            'expected_amount' => 100,
            'paid_amount' => 0,
            'currency' => 'USD',
            'status' => 'pending',
        ];
    }
}
