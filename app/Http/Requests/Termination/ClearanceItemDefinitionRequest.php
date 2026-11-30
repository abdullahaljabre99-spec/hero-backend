<?php

namespace App\Http\Requests\Termination;

use Illuminate\Foundation\Http\FormRequest;

class ClearanceItemDefinitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'is_required' => ['sometimes', 'boolean'],
            'required_document_type_id' => ['nullable', 'integer'],
            'default_responsible_user_id' => ['nullable', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
