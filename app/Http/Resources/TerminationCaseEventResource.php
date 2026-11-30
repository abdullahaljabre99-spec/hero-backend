<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TerminationCaseEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_type' => $this->event_type,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'actor_user_id' => $this->actor_user_id,
            'reason' => $this->reason,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'previous_manager_employee_id' => $this->previous_manager_employee_id,
            'new_manager_employee_id' => $this->new_manager_employee_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
