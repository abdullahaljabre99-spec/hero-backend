<?php

namespace App\Http\Requests\SelfService;

use Illuminate\Foundation\Http\FormRequest;

class CancelOwnLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['cancellation_reason' => ['nullable', 'string', 'max:2000']];
    }
}
