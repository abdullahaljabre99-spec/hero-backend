<?php

namespace App\Http\Requests\Overtime;

use Illuminate\Foundation\Http\FormRequest;

class RejectOvertimeAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by OvertimeAssignmentPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'decision_reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
