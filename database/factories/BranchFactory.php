<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => fake()->city().' Branch',
            'code' => strtoupper(fake()->unique()->lexify('BR???')),
            'status' => 'active',
            'city' => fake()->city(),
            'country' => fake()->country(),
        ];
    }
}
