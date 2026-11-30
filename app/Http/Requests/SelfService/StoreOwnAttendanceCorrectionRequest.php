<?php

namespace App\Http\Requests\SelfService;

use App\Application\Context\SelfServiceContext;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest as Correction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOwnAttendanceCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // permission gate is route middleware; ownership is the context
    }

    public function rules(): array
    {
        $ctx = app(SelfServiceContext::class);

        return [
            'date' => ['required', 'date'],
            'correction_type' => ['required', 'string', Rule::in([
                Correction::TYPE_ADD_IN, Correction::TYPE_ADD_OUT,
                Correction::TYPE_EDIT_IN, Correction::TYPE_EDIT_OUT,
                Correction::TYPE_DELETE_DUPLICATE, Correction::TYPE_EDIT_DAY_RESULT, Correction::TYPE_CORRECT_SHIFT,
            ])],
            // A target movement must be the caller's own movement.
            'target_movement_id' => ['nullable', 'integer', Rule::exists('attendance_raw_movements', 'id')
                ->where('company_id', $ctx->companyId)->where('employee_id', $ctx->employeeId())],
            'new_time' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
