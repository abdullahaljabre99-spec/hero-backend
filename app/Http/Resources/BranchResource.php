<?php

namespace App\Http\Resources;

use App\Domain\Organization\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Branch */
class BranchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'name' => $this->name,
            'code' => $this->code,
            'status' => $this->status,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'state' => $this->state,
            'country' => $this->country,
            'postal_code' => $this->postal_code,
            'geofence_latitude' => $this->geofence_latitude,
            'geofence_longitude' => $this->geofence_longitude,
            'geofence_radius_meters' => $this->geofence_radius_meters,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
