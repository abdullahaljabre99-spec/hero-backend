<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TerminationConflictResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'termination_case_id' => $this->termination_case_id,
            'request_type' => $this->request_type,
            'request_id' => $this->request_id,
            'status_at_detection' => $this->status_at_detection,
            'detected_at' => $this->detected_at?->toIso8601String(),
            'status' => $this->status,
            'resolution' => $this->resolution,
            'resolution_notes' => $this->resolution_notes,
            'resolved_by_user_id' => $this->resolved_by_user_id,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
