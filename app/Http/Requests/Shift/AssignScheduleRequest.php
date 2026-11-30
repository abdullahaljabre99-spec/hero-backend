<?php

namespace App\Http\Requests\Shift;

use App\Domain\Employee\Models\Employee;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $employee = $this->route('employee');

        return $user !== null
            && $employee instanceof Employee
            && $user->can('create', [EmployeeScheduleAssignment::class, $employee]);
    }

    public function rules(): array
    {
        $company = $this->route('company');

        return [
            'work_schedule_id' => ['required', 'integer', Rule::exists('work_schedules', 'id')->where('company_id', $company->id)],
            'shift_id' => ['sometimes', 'nullable', 'integer', Rule::exists('shifts', 'id')->where('company_id', $company->id)],
            'effective_date' => ['required', 'date'],
        ];
    }
}
