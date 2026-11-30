<?php

namespace App\Http\Requests\Lifecycle;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalaryChangeRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = $this->route('company')->id;

        return [
            'change_type' => ['required', Rule::in(['percentage', 'absolute'])],
            'percentage' => ['required_if:change_type,percentage', 'nullable', 'numeric', 'gt:-100', 'lt:1000', 'not_in:0'],
            'target_scope' => ['sometimes', Rule::in(['employees', 'department', 'all_eligible'])],
            'department_id' => ['required_if:target_scope,department', 'nullable', 'integer', Rule::exists('departments', 'id')->where('company_id', $companyId)],
            'employees' => ['required_if:target_scope,employees', 'required_without:target_scope', 'array', 'min:1', 'max:500'],
            'employees.*.employee_id' => ['required', 'integer', 'distinct', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'employees.*.new_salary' => ['required_if:change_type,absolute', 'nullable', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'reason' => ['required', 'string', 'max:2000'],
            'effective_date' => ['required', 'date'],
            // F-11: client-supplied attachment paths are no longer accepted (never stored); this request type has no verified-upload link yet.
        ];
    }
}
