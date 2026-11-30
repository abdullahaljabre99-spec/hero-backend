<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Models\FinancialRequestSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FinancialRequestSetting> */
class FinancialRequestSettingFactory extends Factory
{
    protected $model = FinancialRequestSetting::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'require_active_employment' => true,
            'minimum_service_months' => null,
            'minimum_amount' => null,
            'maximum_amount' => null,
            'block_if_active_liability' => false,
            'max_open_requests' => null,
        ];
    }
}
