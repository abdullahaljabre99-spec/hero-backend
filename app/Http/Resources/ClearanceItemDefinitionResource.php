<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClearanceItemDefinitionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'category' => $this->category,
            'is_required' => $this->is_required,
            'required_document_type_id' => $this->required_document_type_id,
            'default_responsible_user_id' => $this->default_responsible_user_id,
            'is_active' => $this->is_active,
        ];
    }
}
