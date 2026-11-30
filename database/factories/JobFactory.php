<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Job>
 */
class JobFactory extends Factory
{
    protected $model = Job::class;

    public function definition(): array
    {
        return [
            'unit_id' => Unit::factory(),
            // unit_id is nullable on this model (a company may keep a
            // company-wide job/title catalog not pinned to a unit), so
            // this must not assume unit_id is always present.
            'company_id' => function (array $attributes) {
                if (! empty($attributes['unit_id'])) {
                    return Unit::find($attributes['unit_id'])->company_id;
                }

                return Company::factory()->create()->id;
            },
            'title' => fake()->unique()->jobTitle(),
            'code' => strtoupper(fake()->unique()->lexify('JOB???')),
            'level' => null,
            'status' => 'active',
        ];
    }

    public function withoutUnit(): static
    {
        return $this->state(fn () => ['unit_id' => null]);
    }
}
