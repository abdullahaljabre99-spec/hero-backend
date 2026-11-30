<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'requires_expiry_date' => $this->requires_expiry_date,
            'expiry_warning_days' => $this->expiry_warning_days,
            'is_active' => $this->is_active,
        ];
    }
}
