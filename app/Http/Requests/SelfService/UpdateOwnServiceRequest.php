<?php

namespace App\Http\Requests\SelfService;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOwnServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'data' => ['sometimes', 'array'],
            'attachment_id' => ['sometimes', 'nullable', 'integer'], // F-11: upload first, reference by id
        ];
    }
}
