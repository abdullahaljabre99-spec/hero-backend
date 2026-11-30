<?php

namespace App\Http\Requests\FinancialRequest;

use Illuminate\Foundation\Http\FormRequest;

class DecideFinancialRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
