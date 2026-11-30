<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RepaymentPlan> */
class RepaymentPlanFactory extends Factory
{
    protected $model = RepaymentPlan::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => Employee::factory(),
            'financial_request_id' => FinancialRequest::factory(),
            'liability_id' => Liability::factory(),
            'first_installment_date' => now()->addMonth()->toDateString(),
            'installment_count' => 12,
            'installment_amount' => 100,
            'currency' => 'USD',
            'status' => 'active',
            'started_at' => now(),
        ];
    }
}
