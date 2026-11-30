<?php

namespace Database\Factories;

use App\Domain\Attendance\Models\Holiday;
use App\Domain\Company\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Holiday>
 */
class HolidayFactory extends Factory
{
    protected $model = Holiday::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => $this->faker->words(2, true),
            'date' => now()->addDays($this->faker->numberBetween(1, 300))->toDateString(),
        ];
    }
}
