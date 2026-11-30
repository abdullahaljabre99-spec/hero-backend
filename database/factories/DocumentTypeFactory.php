<?php

namespace Database\Factories;

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\DocumentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DocumentType> */
class DocumentTypeFactory extends Factory
{
    protected $model = DocumentType::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'code' => 'type_'.fake()->unique()->numerify('#####'),
            'name' => 'Document Type',
            'requires_expiry_date' => false,
            'expiry_warning_days' => null,
            'is_active' => true,
        ];
    }
}
