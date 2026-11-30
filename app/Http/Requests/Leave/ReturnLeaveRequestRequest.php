<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;

class ReturnLeaveRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by LeaveRequestPolicy::return in the controller
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:2000'],
            'expected_step_order' => ['nullable', 'integer', 'min:1'],
            'expected_step_order' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
