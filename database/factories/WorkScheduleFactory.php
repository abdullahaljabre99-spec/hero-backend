<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Shift\Models\WorkSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkSchedule>
 */
class WorkScheduleFactory extends Factory
{
    protected $model = WorkSchedule::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => 'Schedule '.$this->faker->unique()->numberBetween(1, 9999),
            'code' => 'SCH-'.$this->faker->unique()->numerify('####'),
            'schedule_type' => WorkSchedule::TYPE_SHIFT,
            'status' => 'active',
        ];
    }
}
