<?php

namespace App\Http\Requests\Workflow;

use Illuminate\Foundation\Http\FormRequest;

class ReturnWorkflowInstanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'expected_step_order' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:1', 'max:2000'],
        ];
    }
}
