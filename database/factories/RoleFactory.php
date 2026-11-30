<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    protected $model = Role::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'name' => fake()->unique()->jobTitle(),
            'code' => strtoupper(fake()->unique()->lexify('ROLE???')),
            'status' => 'active',
        ];
    }

    public function platform(): static
    {
        return $this->state(fn () => ['company_id' => null]);
    }
}
