<?php

namespace App\Http\Requests\Attendance;

use App\Domain\Attendance\Models\AttendanceRawMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The "authorized manual entry" source (docs/CLAUDE.md §11) and the
 * manual-fallback ingestion path for any device (docs/CLAUDE.md §11,
 * §14). Every submission is routed through
 * App\Application\Actions\Attendance\RecordRawMovementAction, so
 * duplicate detection applies uniformly regardless of entry method.
 */
class StoreAttendanceRawMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', AttendanceRawMovement::class) ?? false;
    }

    public function rules(): array
    {
        $company = $this->route('company');

        return [
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', $company->id)],
            'device_id' => ['sometimes', 'nullable', 'integer', Rule::exists('attendance_devices', 'id')->where('company_id', $company->id)],
            'occurred_at' => ['required', 'date'],
            'movement_type' => ['sometimes', 'nullable', 'string', Rule::in(['in', 'out'])],
            'external_event_id' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
