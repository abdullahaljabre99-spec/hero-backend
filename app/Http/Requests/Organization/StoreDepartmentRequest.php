<?php

namespace App\Http\Requests\Organization;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use App\Http\Requests\Organization\Rules\BelongsToCompanyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', Rule::unique('departments', 'code')->where('company_id', $company->id)],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'branch_id' => ['sometimes', 'nullable', 'integer', new BelongsToCompanyRule(Branch::class, $company->id)],
        ];
    }
}
