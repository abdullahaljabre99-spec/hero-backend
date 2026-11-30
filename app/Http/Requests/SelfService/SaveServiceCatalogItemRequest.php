<?php

namespace App\Http\Requests\SelfService;

use App\Application\Actions\HrService\ServiceRequestWorkflowCoordinator;
use App\Domain\HrService\Enums\AttachmentPolicy;
use App\Domain\HrService\Enums\ServiceFieldType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveServiceCatalogItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // enforced by ServiceCatalogItemPolicy
    }

    public function rules(): array
    {
        $company = $this->route('company');
        $companyId = is_object($company) ? $company->id : (int) $company;
        $creating = $this->isMethod('POST');
        $req = $creating ? 'required' : 'sometimes';

        return [
            'code' => $creating ? ['required', 'string', 'max:64', 'alpha_dash', Rule::unique('service_catalog_items', 'code')->where('company_id', $companyId)] : ['prohibited'],
            'name' => [$req, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'fields_schema' => ['sometimes', 'array', 'max:50'],
            'fields_schema.*.key' => ['required', 'string', 'max:64', 'alpha_dash', 'distinct'],
            'fields_schema.*.label' => ['required', 'string', 'max:255'],
            'fields_schema.*.type' => ['required', Rule::enum(ServiceFieldType::class)],
            'fields_schema.*.required' => ['sometimes', 'boolean'],
            'fields_schema.*.options' => ['required_if:fields_schema.*.type,select', 'array', 'min:1'],
            'fields_schema.*.options.*' => ['string', 'max:255'],
            'attachment_policy' => ['sometimes', Rule::enum(AttachmentPolicy::class)],
            'responsible_department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('company_id', $companyId)],
            'sla_hours' => ['nullable', 'integer', 'min:1', 'max:87600'],
            'workflow_definition_id' => [
                'nullable',
                'integer',
                Rule::exists('workflow_definitions', 'id')
                    ->where('company_id', $companyId)
                    ->where('operation_type', ServiceRequestWorkflowCoordinator::OPERATION)
                    ->where('status', 'active'),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
