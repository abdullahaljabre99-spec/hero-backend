<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * docs/WORKFLOWS.md §137-147 documents the required inputs; the actual
 * eligibility/balance/overlap checks are domain logic
 * (LeaveEligibilityService), not validation rules — this layer only checks
 * shape/presence.
 */
class StoreLeaveRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by LeaveRequestPolicy in the controller
    }

    public function rules(): array
    {
        $companyId = $this->route('company');

        return [
            'employee_id' => [
                'required', 'integer',
                Rule::exists('employees', 'id')->where('company_id', $companyId),
            ],
            'leave_type_id' => [
                'required', 'integer',
                Rule::exists('leave_types', 'id')->where('company_id', $companyId),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'half_day_start' => ['boolean'],
            'half_day_end' => ['boolean'],
            'request_unit' => ['sometimes', Rule::in(['days', 'hours'])],
            'start_time' => ['required_if:request_unit,hours', 'date_format:H:i'],
            'end_time' => ['required_if:request_unit,hours', 'date_format:H:i', 'after:start_time'],
            'reason' => ['nullable', 'string', 'max:2000'],
            // F-11: documents are uploaded first (POST /companies/{company}/attachments); the legacy
            // free-text `attachment_path` is no longer accepted.
            'attachment_id' => ['nullable', 'integer'],
        ];
    }
}
