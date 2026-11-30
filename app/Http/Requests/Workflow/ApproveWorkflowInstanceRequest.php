<?php

namespace App\Http\Requests\Workflow;

use Illuminate\Foundation\Http\FormRequest;

class ApproveWorkflowInstanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'expected_step_order' => ['required', 'integer', 'min:1'],
            'scores' => ['sometimes', 'array'],
            'scores.*.criterion_id' => ['required', 'integer'],
            'scores.*.score' => ['nullable', 'numeric', 'min:0'],
            'scores.*.comments' => ['nullable', 'string'],
        ];
    }
}
