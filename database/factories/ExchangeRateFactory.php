<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExchangeRate> */
class ExchangeRateFactory extends Factory
{
    protected $model = ExchangeRate::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'source_currency' => 'EUR',
            'target_currency' => 'USD',
            'rate' => 1.10,
            'effective_date' => '2026-01-01',
            'source_reference' => 'manual',
            'created_by_user_id' => null,
            'created_at' => now(),
        ];
    }
}
