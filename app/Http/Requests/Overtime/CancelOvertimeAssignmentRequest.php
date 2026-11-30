<?php

namespace App\Http\Requests\Overtime;

use Illuminate\Foundation\Http\FormRequest;

class CancelOvertimeAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by OvertimeAssignmentPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'cancellation_reason' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
