<?php

namespace App\Http\Requests\Overtime;

use Illuminate\Foundation\Http\FormRequest;

class RejectOvertimeHoursRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by OvertimeResultPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
