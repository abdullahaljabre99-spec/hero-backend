<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServiceCatalogItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'fields_schema' => $this->fields_schema ?? [],
            'attachment_policy' => $this->attachment_policy->value,
            'responsible_department_id' => $this->responsible_department_id,
            'sla_hours' => $this->sla_hours,
            'workflow_definition_id' => $this->workflow_definition_id,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
