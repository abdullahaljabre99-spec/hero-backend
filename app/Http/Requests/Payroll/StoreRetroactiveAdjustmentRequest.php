<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRetroactiveAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by RetroactiveAdjustmentPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer'],
            'original_period_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'direction' => ['required', Rule::in(['addition', 'deduction'])],
            'currency' => ['nullable', 'string', 'size:3'],
            'explanation' => ['required', 'string', 'max:2000'],
            'source_type' => ['nullable', 'string', 'max:64'],
            'source_id' => ['nullable', 'integer'],
        ];
    }
}
