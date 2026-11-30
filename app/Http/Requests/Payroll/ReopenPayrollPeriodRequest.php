<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

class ReopenPayrollPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by PayrollPeriodPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
