<?php

namespace App\Http\Requests\Lifecycle;

use Illuminate\Foundation\Http\FormRequest;

class UpdateLifecycleSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'contract_expiry_warning_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'document_expiry_warning_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'probation_warning_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'probation_default_duration_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'allow_probation_termination' => ['sometimes', 'boolean'],
        ];
    }
}
