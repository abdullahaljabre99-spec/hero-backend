<?php

namespace App\Http\Requests\Employee;

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Employee::class) ?? false;
    }

    public function rules(): array
    {
        /** @var Company $company */
        $company = $this->route('company');

        return [
            'employee_number' => [
                'required', 'string', 'max:50',
                Rule::unique('employees', 'employee_number')->where('company_id', $company->id),
            ],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'identity_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'father_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mother_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'employee_category' => ['sometimes', 'nullable', 'string', Rule::in(['permanent', 'temporary', 'contract', 'probation', 'part_time'])],
            'company_id' => ['sometimes', 'integer', Rule::in([(int) $company->id])],

            // Cross-company reference checks use Rule::exists()->where(),
            // matching the same scoping technique StoreBranchRequest uses
            // for uniqueness (Rule::unique()->where('company_id', ...)).
            // The existing App\Http\Requests\Organization\Rules\
            // BelongsToCompanyRule class was not in the supplied evidence
            // bundle (only its filename was known), so its exact
            // constructor signature could not be confirmed — this
            // achieves the identical same-company validation result
            // using only confirmed, stock Laravel validation.
            'branch_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('branches', 'id')->where('company_id', $company->id),
            ],
            'department_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('departments', 'id')->where('company_id', $company->id),
            ],
            'section_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('sections', 'id')->where('company_id', $company->id),
            ],
            'unit_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('units', 'id')->where('company_id', $company->id),
            ],
            'job_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('job_titles', 'id')->where('company_id', $company->id),
            ],
            'manager_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('employees', 'id')->where('company_id', $company->id),
            ],

            'hire_date' => ['sometimes', 'nullable', 'date'],
            'work_start_date' => ['sometimes', 'nullable', 'date'],

            'current_salary' => ['nullable', 'numeric', 'min:0', 'required_with:salary_currency'],
            'salary_currency' => ['nullable', 'string', 'size:3', 'required_with:current_salary'],

            'probation_start_date' => ['sometimes', 'nullable', 'date'],
            'probation_end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:probation_start_date'],
            'termination_date' => ['sometimes', 'nullable', 'date'],
            'contract_end_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:hire_date'],
        ];
    }
}
