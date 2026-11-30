<?php

namespace App\Http\Requests\Workflow;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Only top-level definition fields (name/status) are editable here.
 * Condition sets/steps are immutable after creation via this endpoint —
 * existing instances already snapshot their own steps independently, so
 * this is a scope choice for simplicity, not a snapshot-safety requirement.
 * A future enhancement could add a dedicated sync endpoint if needed.
 */
class UpdateWorkflowDefinitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
        ];
    }
}
