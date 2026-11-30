<?php

namespace App\Http\Requests\Overtime;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOvertimeRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by OvertimeRulePolicy in the controller
    }

    public function rules(): array
    {
        return [
            'minimum_overtime_minutes' => ['sometimes', 'integer', 'min:0'],
            'maximum_overtime_minutes_per_assignment' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'maximum_overtime_minutes_per_day' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'maximum_overtime_minutes_per_month' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'rounding_increment_minutes' => ['sometimes', 'integer', 'min:1'],
            'rounding_method' => ['sometimes', Rule::in(['nearest', 'up', 'down'])],
            'normal_calculation_rate' => ['sometimes', 'numeric', 'min:0'],
            'holiday_calculation_rate' => ['sometimes', 'numeric', 'min:0'],
            'night_calculation_rate' => ['sometimes', 'numeric', 'min:0'],
        ];
    }
}
