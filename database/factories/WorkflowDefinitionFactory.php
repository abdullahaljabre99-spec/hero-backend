<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Workflow\Models\WorkflowDefinition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkflowDefinition>
 */
class WorkflowDefinitionFactory extends Factory
{
    protected $model = WorkflowDefinition::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'operation_type' => 'test_operation',
            'name' => fake()->unique()->words(3, true),
            'version' => 1,
            'status' => 'active',
        ];
    }
}
