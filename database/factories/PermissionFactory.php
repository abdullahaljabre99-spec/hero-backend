<?php

namespace Database\Factories;

use App\Domain\Identity\Models\Permission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Permission>
 */
class PermissionFactory extends Factory
{
    protected $model = Permission::class;

    public function definition(): array
    {
        return [
            'key' => 'test.'.fake()->unique()->word(),
            'label' => fake()->words(3, true),
            'status' => 'active',
        ];
    }
}
