<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Overtime\Models\OvertimeRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeRule>
 */
class OvertimeRuleFactory extends Factory
{
    protected $model = OvertimeRule::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'minimum_overtime_minutes' => 30,
            'maximum_overtime_minutes_per_assignment' => 240,
            'maximum_overtime_minutes_per_day' => 240,
            'maximum_overtime_minutes_per_month' => 3000,
            'rounding_increment_minutes' => 15,
            'rounding_method' => 'nearest',
            'normal_calculation_rate' => 1.00,
            'holiday_calculation_rate' => 1.50,
            'night_calculation_rate' => 1.25,
        ];
    }
}
