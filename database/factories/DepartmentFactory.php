<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    protected $model = Department::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'name' => fake()->unique()->jobTitle().' Department',
            'code' => strtoupper(fake()->unique()->lexify('DPT???')),
            'status' => 'active',
        ];
    }
}
