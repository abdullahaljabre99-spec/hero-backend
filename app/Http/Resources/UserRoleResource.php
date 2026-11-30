<?php

namespace App\Http\Resources;

use App\Domain\Identity\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Role */
class UserRoleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'role_id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'company_id' => $this->pivot?->company_id ?? $this->company_id,
        ];
    }
}
