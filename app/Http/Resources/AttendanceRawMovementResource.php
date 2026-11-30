<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceRawMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_id' => $this->employee_id,
            'employee_number' => $this->employee_number ?? $this->employee?->employee_number,
            'employee_name' => $this->employee
                ? trim($this->employee->first_name.' '.$this->employee->last_name)
                : null,
            'device_id' => $this->device_id,
            'device_name' => $this->device?->name,
            'device_code' => $this->device?->code,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            'occurred_at' => $this->occurred_at,
            'movement_type' => $this->movement_type,
            'verification_method' => $this->raw_payload['verification_method'] ?? null,
            'source' => $this->source,
            'external_event_id' => $this->external_event_id,
            'status' => $this->status,
            'imported_at' => $this->imported_at,
            'created_at' => $this->created_at,
        ];
    }
}
