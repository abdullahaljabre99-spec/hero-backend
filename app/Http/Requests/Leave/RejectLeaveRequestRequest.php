<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;

/**
 * docs/WORKFLOWS.md §28: "avoid generic messages when the cause is known" —
 * a rejection must always carry an explicit reason.
 */
class RejectLeaveRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by LeaveRequestPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'decision_reason' => ['required', 'string', 'max:2000'],
            'expected_step_order' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
