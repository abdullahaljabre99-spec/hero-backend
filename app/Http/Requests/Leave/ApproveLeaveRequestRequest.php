<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Approval payload. No fields are strictly required — an approver may
 * approve without additional notes.
 */
class ApproveLeaveRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by LeaveRequestPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'decision_reason' => ['nullable', 'string', 'max:2000'],
            'expected_step_order' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
