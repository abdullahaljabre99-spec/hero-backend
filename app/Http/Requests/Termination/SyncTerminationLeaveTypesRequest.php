<?php

namespace App\Http\Requests\Termination;

use Illuminate\Foundation\Http\FormRequest;

class SyncTerminationLeaveTypesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'leave_type_ids' => ['present', 'array'],
            'leave_type_ids.*' => ['integer', 'distinct'],
        ];
    }
}
