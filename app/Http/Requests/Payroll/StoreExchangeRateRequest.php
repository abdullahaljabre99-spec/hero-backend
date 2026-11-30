<?php

namespace App\Http\Requests\Payroll;

use Illuminate\Foundation\Http\FormRequest;

class StoreExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by ExchangeRatePolicy in the controller
    }

    public function rules(): array
    {
        return [
            'source_currency' => ['required', 'string', 'size:3'],
            'target_currency' => ['required', 'string', 'size:3', 'different:source_currency'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'effective_date' => ['required', 'date'],
            'source_reference' => ['nullable', 'string', 'max:255'],
        ];
    }
}
