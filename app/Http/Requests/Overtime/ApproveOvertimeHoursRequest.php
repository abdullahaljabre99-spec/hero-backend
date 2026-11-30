<?php

namespace App\Http\Requests\Overtime;

use Illuminate\Foundation\Http\FormRequest;

/**
 * docs/WORKFLOWS.md §11 "Hours Approval": approved_minutes is optional —
 * when omitted, ApproveOvertimeHoursAction derives it from the
 * calculation service's rounded/capped suggestion.
 */
class ApproveOvertimeHoursRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by OvertimeResultPolicy in the controller
    }

    public function rules(): array
    {
        return [
            'approved_minutes' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
