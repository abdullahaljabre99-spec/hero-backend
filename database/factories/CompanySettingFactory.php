<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\CompanySetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CompanySetting>
 */
class CompanySettingFactory extends Factory
{
    protected $model = CompanySetting::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'timezone' => 'UTC',
            'locale' => 'en',
            'date_format' => 'Y-m-d',
            'time_format' => 'H:i',
            'default_currency' => 'USD',
            'fiscal_year_start_month' => 1,
            'fiscal_year_start_day' => 1,
        ];
    }
}
