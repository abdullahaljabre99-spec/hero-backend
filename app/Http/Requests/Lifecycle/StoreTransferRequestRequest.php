<?php

namespace App\Http\Requests\Lifecycle;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTransferRequestRequest extends FormRequest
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
            'new_branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'new_department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('company_id', $companyId)],
            'new_section_id' => ['nullable', 'integer', Rule::exists('sections', 'id')->where('company_id', $companyId)],
            'new_job_id' => ['nullable', 'integer', Rule::exists('job_titles', 'id')->where('company_id', $companyId)],
            'new_manager_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'effective_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }
}
