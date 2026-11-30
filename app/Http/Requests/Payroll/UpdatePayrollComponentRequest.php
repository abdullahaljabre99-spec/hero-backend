<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePayrollComponentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by PayrollComponentPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'code' => ['sometimes', 'string', 'max:100'],
            'type' => ['sometimes', Rule::in(['addition', 'deduction'])],
            'amount_type' => ['sometimes', Rule::in(['fixed', 'percentage'])],
            'category' => ['sometimes', Rule::in(['allowance', 'incentive', 'commission', 'other'])],
            'fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'percentage_value' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'currency' => ['nullable', 'string', 'size:3'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'show_on_payslip' => ['sometimes', 'boolean'],
            'affects_gross' => ['sometimes', 'boolean'],
            'affects_net' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'employee_ids' => ['sometimes', 'nullable', 'array'],
            'employee_ids.*' => ['integer', 'distinct'],
        ];
    }
}
