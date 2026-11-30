<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Shift\Models\Shift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    protected $model = Shift::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => 'Shift '.$this->faker->unique()->numberBetween(1, 9999),
            'code' => 'SH-'.$this->faker->unique()->numerify('####'),
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'break_minutes' => 60,
            'workdays' => [1, 2, 3, 4, 5],
            'grace_period_minutes' => 10,
            'late_threshold_minutes' => 10,
            'early_exit_threshold_minutes' => 10,
            'is_night_shift' => false,
            'status' => 'active',
        ];
    }

    public function overnight(): static
    {
        return $this->state(fn () => [
            'start_time' => '22:00:00',
            'end_time' => '06:00:00',
            'is_night_shift' => true,
        ]);
    }
}
