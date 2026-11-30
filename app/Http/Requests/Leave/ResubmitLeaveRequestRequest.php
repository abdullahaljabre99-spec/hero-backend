<?php

namespace App\Http\Requests\Leave;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Only fields that cannot invalidate the held reservation may be edited. Unknown keys (employee,
 * leave type, attachment, status, ...) are rejected rather than silently ignored.
 */
class ResubmitLeaveRequestRequest extends FormRequest
{
    private const ALLOWED = ['start_date', 'end_date', 'half_day_start', 'half_day_end', 'reason'];

    public function authorize(): bool
    {
        return true; // enforced by LeaveRequestPolicy::resubmit in the controller
    }

    public function rules(): array
    {
        return [
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['sometimes', 'date', 'after_or_equal:start_date'],
            'half_day_start' => ['sometimes', 'boolean'],
            'half_day_end' => ['sometimes', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            foreach (array_diff(array_keys($this->all()), self::ALLOWED) as $field) {
                $validator->errors()->add($field, "The {$field} field cannot be changed on a returned request.");
            }
        });
    }
}
