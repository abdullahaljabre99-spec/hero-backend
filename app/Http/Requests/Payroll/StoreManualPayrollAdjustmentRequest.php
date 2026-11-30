<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreManualPayrollAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by PayrollManualAdjustmentPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'new_value' => ['required', 'numeric', 'min:0'],
            'direction' => ['required', Rule::in(['addition', 'deduction'])],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
