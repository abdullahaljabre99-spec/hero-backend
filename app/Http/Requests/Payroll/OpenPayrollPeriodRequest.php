<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

class OpenPayrollPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by PayrollPeriodPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'period_label' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date'],
            'payment_date' => ['nullable', 'date'],
            'currency' => ['nullable', 'string', 'size:3'],
        ];
    }
}
