<?php

namespace App\Http\Requests\Termination;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveOpenRequestConflictRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'resolution' => ['required', 'string', Rule::in(['acknowledged', 'resolved_externally'])],
            'notes' => ['required', 'string', 'max:2000'],
        ];
    }
}
