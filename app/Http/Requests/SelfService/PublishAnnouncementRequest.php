<?php

namespace App\Http\Requests\SelfService;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublishAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by AnnouncementPolicy
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $cid = is_object($company) ? $company->id : (int) $company;
        $in = fn (string $table) => [Rule::exists($table, 'id')->where('company_id', $cid)];

        return [
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'audience_type' => ['required', Rule::in(['all', 'selected'])],
            'branch_ids' => ['array'], 'branch_ids.*' => ['integer', ...$in('branches')],
            'department_ids' => ['array'], 'department_ids.*' => ['integer', ...$in('departments')],
            'section_ids' => ['array'], 'section_ids.*' => ['integer', ...$in('sections')],
            'employee_ids' => ['array'], 'employee_ids.*' => ['integer', ...$in('employees')],
        ];
    }

    public function after(): array
    {
        return [function ($validator) {
            if ($this->input('audience_type') === 'selected'
                && ! array_filter([$this->input('branch_ids'), $this->input('department_ids'), $this->input('section_ids'), $this->input('employee_ids')])) {
                $validator->errors()->add('audience_type', 'A selected audience needs at least one branch, department, section or employee.');
            }
        }];
    }
}
