<?php

namespace App\Http\Requests\Workflow;

use App\Domain\Workflow\Services\WorkflowDefinitionValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWorkflowDefinitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $companyId = $this->route('company')?->id;

        return [
            'operation_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'version' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],

            'condition_sets' => ['required', 'array', 'min:1'],
            'condition_sets.*.name' => ['required', 'string', 'max:255'],
            'condition_sets.*.priority' => ['sometimes', 'integer', 'min:0'],
            'condition_sets.*.conditions' => ['sometimes', 'nullable', 'array'],
            'condition_sets.*.is_default' => ['sometimes', 'boolean'],

            'condition_sets.*.steps' => ['required', 'array', 'min:1'],
            'condition_sets.*.steps.*.step_order' => ['required', 'integer', 'min:1'],
            'condition_sets.*.steps.*.name' => ['required', 'string', 'max:255'],
            'condition_sets.*.steps.*.approver_strategy_type' => ['required', 'string', 'max:100'],
            'condition_sets.*.steps.*.approver_strategy_config' => ['sometimes', 'nullable', 'array'],
            'condition_sets.*.steps.*.is_final_approval' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Structural validation (F-06/F-09) is delegated to WorkflowDefinitionValidator, the same rules
     * the activation path and the runtime guards use: consecutive step orders, final-approval only on
     * the last step, and exactly one default condition set for an active definition.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $errors = app(WorkflowDefinitionValidator::class)->validate(
                $this->input('condition_sets', []),
                (string) $this->input('status', 'active'),
            );

            foreach ($errors as $key => $message) {
                $validator->errors()->add($key, $message);
            }
        });
    }
}
