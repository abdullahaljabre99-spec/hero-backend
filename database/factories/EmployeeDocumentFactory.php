<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeDocument> */
class EmployeeDocumentFactory extends Factory
{
    protected $model = EmployeeDocument::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'employee_id' => fn (array $attributes) => Employee::factory()->create(['company_id' => $attributes['company_id']])->id,
            'document_type_id' => fn (array $attributes) => DocumentType::factory()->create(['company_id' => $attributes['company_id']])->id,
            'number' => 'DOC-'.fake()->unique()->numerify('#####'),
            'issue_date' => '2025-01-01',
            'expiry_date' => '2027-01-01',
            'status' => 'active',
        ];
    }
}
