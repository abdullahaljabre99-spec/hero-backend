<?php

namespace App\Http\Requests\Shift;

use App\Domain\Shift\Models\WorkSchedule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWorkScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', WorkSchedule::class) ?? false;
    }

    public function rules(): array
    {
        $company = $this->route('company');

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', Rule::unique('work_schedules', 'code')->where('company_id', $company->id)],
            'schedule_type' => ['required', 'string', Rule::in([
                WorkSchedule::TYPE_FIXED, WorkSchedule::TYPE_VARIABLE, WorkSchedule::TYPE_WEEKLY,
                WorkSchedule::TYPE_MONTHLY, WorkSchedule::TYPE_SHIFT, WorkSchedule::TYPE_NO_PUNCH,
            ])],
            'shift_id' => [
                Rule::requiredIf(fn () => $this->input('schedule_type') === WorkSchedule::TYPE_SHIFT),
                'nullable', 'integer',
                Rule::exists('shifts', 'id')->where('company_id', $company->id),
            ],
            'config' => ['sometimes', 'nullable', 'array'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
        ];
    }
}
