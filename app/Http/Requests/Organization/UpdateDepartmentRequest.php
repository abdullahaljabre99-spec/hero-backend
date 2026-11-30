<?php

namespace App\Http\Requests\Organization;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Http\Requests\Organization\Rules\BelongsToCompanyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');
        /** @var Department $department */
        $department = $this->route('department');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes', 'required', 'string', 'max:50',
                Rule::unique('departments', 'code')->where('company_id', $company->id)->ignore($department->id),
            ],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'branch_id' => ['sometimes', 'nullable', 'integer', new BelongsToCompanyRule(Branch::class, $company->id)],
        ];
    }
}
