<?php

namespace App\Http\Requests\Attendance;

use App\Domain\Attendance\Models\AttendanceCorrectionRequest as CorrectionModel;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RequestAttendanceCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', CorrectionModel::class) ?? false;
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $employee = $this->route('employee');

        return [
            'date' => ['required', 'date'],
            'correction_type' => ['required', 'string', Rule::in([
                CorrectionModel::TYPE_ADD_IN, CorrectionModel::TYPE_ADD_OUT,
                CorrectionModel::TYPE_EDIT_IN, CorrectionModel::TYPE_EDIT_OUT,
                CorrectionModel::TYPE_DELETE_DUPLICATE, CorrectionModel::TYPE_EDIT_DAY_RESULT,
                CorrectionModel::TYPE_CORRECT_SHIFT,
            ])],
            'target_movement_id' => ['sometimes', 'nullable', 'integer', Rule::exists('attendance_raw_movements', 'id')
                ->where('company_id', $company->id)
                ->where('employee_id', $employee->id)],
            'new_time' => ['sometimes', 'nullable', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $type = $this->input('correction_type');
            $company = $this->route('company');
            $employee = $this->route('employee');
            $date = $this->input('date');
            $targetMovementId = $this->input('target_movement_id');

            if (in_array($type, [
                CorrectionModel::TYPE_ADD_IN,
                CorrectionModel::TYPE_ADD_OUT,
                CorrectionModel::TYPE_EDIT_IN,
                CorrectionModel::TYPE_EDIT_OUT,
            ], true) && ! $this->filled('new_time')) {
                $validator->errors()->add('new_time', 'The corrected punch time is required for this correction type.');
            }

            if (in_array($type, [
                CorrectionModel::TYPE_EDIT_IN,
                CorrectionModel::TYPE_EDIT_OUT,
                CorrectionModel::TYPE_DELETE_DUPLICATE,
            ], true) && ! $this->filled('target_movement_id')) {
                $validator->errors()->add('target_movement_id', 'The target raw movement is required for this correction type.');
            }

            if ($this->filled('target_movement_id') && $company && $employee && $date) {
                $target = AttendanceRawMovement::query()
                    ->whereKey((int) $targetMovementId)
                    ->where('company_id', $company->id)
                    ->where('employee_id', $employee->id)
                    ->whereDate('occurred_at', $date)
                    ->first();

                if (! $target) {
                    $validator->errors()->add(
                        'target_movement_id',
                        'The selected fingerprint movement must belong to the selected employee and attendance date.'
                    );
                }
            }
        });
    }
}
