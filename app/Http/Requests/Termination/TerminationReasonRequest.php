<?php

namespace App\Http\Requests\Termination;

use App\Domain\Termination\Models\TerminationReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TerminationReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:255'],
            'final_employee_status' => ['sometimes', 'string', Rule::in(TerminationReason::FINAL_STATUSES)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
