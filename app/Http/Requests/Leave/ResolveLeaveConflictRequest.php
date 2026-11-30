<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;

class ResolveLeaveConflictRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by LeaveConflictPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'resolution_note' => ['required', 'string', 'max:2000'],
        ];
    }
}
