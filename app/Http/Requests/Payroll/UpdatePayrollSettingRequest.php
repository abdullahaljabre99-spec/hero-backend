<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePayrollSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by PayrollSettingPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'standard_month_days' => ['sometimes', 'integer', 'min:1', 'max:31'],
            'standard_hours_per_day' => ['sometimes', 'numeric', 'min:0.1', 'max:24'],
            'overtime_rate_multiplier' => ['sometimes', 'numeric', 'min:0'],
            'late_deduction_method' => ['sometimes', 'in:none,hourly,daily'],
            'late_deduction_rate_multiplier' => ['sometimes', 'numeric', 'min:0'],
            'absence_deduction_method' => ['sometimes', 'in:none,daily,hourly'],
            'absence_deduction_rate_multiplier' => ['sometimes', 'numeric', 'min:0'],
            'abnormal_salary_variance_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'block_on_missing_salary' => ['sometimes', 'boolean'],
            'block_on_missing_attendance' => ['sometimes', 'boolean'],
            'block_on_abnormal_salary' => ['sometimes', 'boolean'],
            'block_on_unapproved_overtime' => ['sometimes', 'boolean'],
            'block_on_loan_without_repayment_plan' => ['sometimes', 'boolean'],
            'calculation_profiles' => ['sometimes', 'nullable', 'array'],
            'calculation_profiles.*.id' => ['required', 'string'],
            'calculation_profiles.*.name' => ['required', 'string', 'max:255'],
            'calculation_profiles.*.absence_deduction_rate' => ['required', 'numeric', 'min:0'],
            'calculation_profiles.*.late_deduction_rate' => ['required', 'numeric', 'min:0'],
            'calculation_profiles.*.early_exit_deduction_rate' => ['required', 'numeric', 'min:0'],
            'calculation_profiles.*.first_deduction_rate' => ['required', 'numeric', 'min:0'],
            'calculation_profiles.*.second_deduction_rate' => ['required', 'numeric', 'min:0'],
            'calculation_profiles.*.holiday_deduction_rate' => ['required', 'numeric', 'min:0'],
            'calculation_profiles.*.standard_hours_per_day' => ['required', 'numeric', 'min:0.1', 'max:24'],
            'calculation_profiles.*.standard_month_days' => ['required', 'integer', 'min:1', 'max:31'],
            'calculation_profiles.*.absence_deduction_method' => ['required', 'in:none,daily,hourly'],
            'calculation_profiles.*.late_deduction_method' => ['required', 'in:none,daily,hourly'],
            'calculation_profiles.*.early_exit_deduction_method' => ['required', 'in:none,daily,hourly'],
            'employee_profile_assignments' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
