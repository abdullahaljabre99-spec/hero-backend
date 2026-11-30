<?php

namespace App\Http\Requests\Shift;

use App\Http\Requests\Concerns\GuardsRouteRecordCompany;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateShiftRequest extends FormRequest
{
    use GuardsRouteRecordCompany;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->recordInRouteCompany($this->route('shift'))) ?? false;
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $shift = $this->route('shift');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('shifts', 'code')->where('company_id', $company->id)->ignore($shift->id)],
            'start_time' => ['sometimes', 'required', 'date_format:H:i:s'],
            'end_time' => ['sometimes', 'required', 'date_format:H:i:s'],
            'break_minutes' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'workdays' => ['sometimes', 'array', 'min:1'],
            'workdays.*' => ['integer', 'between:1,7'],
            'grace_period_minutes' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'late_threshold_minutes' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'early_exit_threshold_minutes' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_night_shift' => ['sometimes', 'boolean'],
            'overtime_allowed_after_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'planned_hours' => ['sometimes', 'required', 'numeric', 'min:0.25', 'max:24'],
            'overtime_start_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'night_rules' => ['sometimes', 'nullable', 'array'],
            'night_rules.*' => ['nullable'],
            'overtime_rules' => ['sometimes', 'nullable', 'array'],
            'overtime_rules.*' => ['nullable'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
        ];
    }
}
