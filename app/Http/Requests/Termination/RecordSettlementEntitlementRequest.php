<?php

namespace App\Http\Requests\Termination;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordSettlementEntitlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'outcome' => ['required', Rule::in(['included', 'not_applicable'])],
            'reason' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
