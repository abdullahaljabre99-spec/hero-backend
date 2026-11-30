<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceDeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $integrationConfig = (array) ($this->integration_config ?? []);

        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'branch_id' => $this->branch_id,
            'name' => $this->name,
            'code' => $this->code,
            'location' => $this->location,
            'device_type' => $this->device_type,
            'verification_method' => $this->verification_method,
            'status' => $this->status,
            'added_at' => $this->added_at,
            'notes' => $this->notes,
            'last_ingest_at' => $this->last_ingest_at,
            'integration_config' => [
                'connector' => $integrationConfig['connector'] ?? 'manual',
                'host' => $integrationConfig['host'] ?? null,
                'port' => $integrationConfig['port'] ?? 4370,
                'timezone' => $integrationConfig['timezone'] ?? null,
                'password_ref' => $integrationConfig['password_ref'] ?? null,
                'initial_lookback_days' => $integrationConfig['initial_lookback_days'] ?? 7,
            ],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
