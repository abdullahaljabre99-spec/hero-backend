<?php

namespace Database\Factories;

use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    protected $model = Unit::class;

    public function definition(): array
    {
        return [
            'section_id' => Section::factory(),
            'company_id' => fn (array $attributes) => Section::find($attributes['section_id'])->company_id,
            'name' => fake()->unique()->word().' Unit',
            'code' => strtoupper(fake()->unique()->lexify('UNT???')),
            'status' => 'active',
        ];
    }
}
