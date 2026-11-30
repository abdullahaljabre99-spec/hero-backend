<?php

namespace App\Http\Requests\Organization;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Section;
use App\Http\Requests\Organization\Rules\BelongsToCompanyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');
        /** @var Section $section */
        $section = $this->route('section');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes', 'required', 'string', 'max:50',
                Rule::unique('sections', 'code')->where('company_id', $company->id)->ignore($section->id),
            ],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'department_id' => ['sometimes', 'required', 'integer', new BelongsToCompanyRule(Department::class, $company->id)],
        ];
    }
}
