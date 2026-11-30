<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FinancialRequestType> */
class FinancialRequestTypeFactory extends Factory
{
    protected $model = FinancialRequestType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'loan',
            'name' => 'Loan',
            'description' => null,
            'is_active' => true,
        ];
    }
}
