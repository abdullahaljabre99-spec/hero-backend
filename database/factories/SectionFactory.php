<?php

namespace Database\Factories;

use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Section;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Section>
 */
class SectionFactory extends Factory
{
    protected $model = Section::class;

    public function definition(): array
    {
        return [
            // department_id is resolved first; company_id is then derived
            // from that same department so both always agree — avoids the
            // composite (department_id, company_id) foreign key ever being
            // violated by a default factory call.
            'department_id' => Department::factory(),
            'company_id' => fn (array $attributes) => Department::find($attributes['department_id'])->company_id,
            'name' => fake()->unique()->word().' Section',
            'code' => strtoupper(fake()->unique()->lexify('SEC???')),
            'status' => 'active',
        ];
    }
}
