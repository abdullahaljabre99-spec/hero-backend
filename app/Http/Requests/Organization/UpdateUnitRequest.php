<?php

namespace App\Http\Requests\Organization;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use App\Http\Requests\Organization\Rules\BelongsToCompanyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');
        /** @var Unit $unit */
        $unit = $this->route('unit');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes', 'required', 'string', 'max:50',
                Rule::unique('units', 'code')->where('company_id', $company->id)->ignore($unit->id),
            ],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'section_id' => ['sometimes', 'required', 'integer', new BelongsToCompanyRule(Section::class, $company->id)],
        ];
    }
}
