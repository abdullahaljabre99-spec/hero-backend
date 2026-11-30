<?php

namespace App\Http\Requests\Attendance;

use App\Http\Requests\Concerns\GuardsRouteRecordCompany;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Require an explicit resolution" (docs/WORKFLOWS.md §29) — a
 * resolution_note is mandatory, never an empty-body status flip.
 */
class ResolveAttendanceExceptionRequest extends FormRequest
{
    use GuardsRouteRecordCompany;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->recordInRouteCompany($this->route('exception'))) ?? false;
    }

    public function rules(): array
    {
        return [
            'resolution_note' => ['required', 'string', 'max:1000'],
        ];
    }
}
