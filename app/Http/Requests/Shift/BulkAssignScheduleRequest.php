<?php

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkAssignScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $company = $this->route('company');

        return [
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('employees', 'id')->where('company_id', $company->id),
            ],
            'work_schedule_id' => [
                'required',
                'integer',
                Rule::exists('work_schedules', 'id')->where('company_id', $company->id),
            ],
            'shift_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('shifts', 'id')->where('company_id', $company->id),
            ],
            'effective_date' => ['required', 'date'],
        ];
    }
}
