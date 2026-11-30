<?php

namespace App\Http\Requests\Shift;

use App\Domain\Shift\Models\WorkSchedule;
use App\Http\Requests\Concerns\GuardsRouteRecordCompany;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWorkScheduleRequest extends FormRequest
{
    use GuardsRouteRecordCompany;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->recordInRouteCompany($this->route('workSchedule'))) ?? false;
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $workSchedule = $this->route('workSchedule');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('work_schedules', 'code')->where('company_id', $company->id)->ignore($workSchedule->id)],
            'schedule_type' => ['sometimes', 'required', 'string', Rule::in([
                WorkSchedule::TYPE_FIXED, WorkSchedule::TYPE_VARIABLE, WorkSchedule::TYPE_WEEKLY,
                WorkSchedule::TYPE_MONTHLY, WorkSchedule::TYPE_SHIFT, WorkSchedule::TYPE_NO_PUNCH,
            ])],
            'shift_id' => ['sometimes', 'nullable', 'integer', Rule::exists('shifts', 'id')->where('company_id', $company->id)],
            'config' => ['sometimes', 'nullable', 'array'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
        ];
    }
}
