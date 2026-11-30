<?php

namespace App\Http\Requests\Lifecycle;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePromotionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = $this->route('company')->id;

        return [
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'new_job_id' => ['required', 'integer', Rule::exists('job_titles', 'id')->where('company_id', $companyId)],
            'new_level' => ['nullable', 'string', 'max:100'],
            'new_salary' => ['nullable', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'position_effective_date' => ['required', 'date'],
            'salary_effective_date' => ['required_with:new_salary', 'nullable', 'date', 'after_or_equal:position_effective_date'],
            'effective_date' => ['sometimes', 'nullable', 'date'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }
}
