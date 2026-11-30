<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveConflictResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_id' => $this->employee_id,
            'leave_request_id' => $this->leave_request_id,
            'conflict_date' => $this->conflict_date?->toDateString(),
            'conflict_type' => $this->conflict_type,
            'related_type' => $this->related_type,
            'related_id' => $this->related_id,
            'status' => $this->status,
            'resolution_note' => $this->resolution_note,
            'resolved_by_user_id' => $this->resolved_by_user_id,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
