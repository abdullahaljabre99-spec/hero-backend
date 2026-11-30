<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Models\Liability;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Liability> */
class LiabilityFactory extends Factory
{
    protected $model = Liability::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => Employee::factory(),
            'source_type' => 'financial_request',
            'source_id' => 1,
            'original_amount' => 1200,
            'paid_amount' => 0,
            'remaining_amount' => 1200,
            'currency' => 'USD',
            'status' => 'active',
            'opened_at' => now()->toDateString(),
        ];
    }
}
