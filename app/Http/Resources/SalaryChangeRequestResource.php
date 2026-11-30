<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SalaryChangeRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'change_type' => $this->change_type?->value,
            'percentage' => $this->percentage,
            'target_scope' => $this->target_scope?->value,
            'target_department_id' => $this->target_department_id,
            'reason' => $this->reason,
            'effective_date' => $this->effective_date?->toDateString(),
            'attachment_path' => $this->attachment_path,
            'status' => $this->status?->value,
            'workflow_instance_id' => $this->workflow_instance_id,
            'created_by_user_id' => $this->created_by_user_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'decided_by_user_id' => $this->decided_by_user_id,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_reason' => $this->decision_reason,
            'executed_by_user_id' => $this->executed_by_user_id,
            'executed_at' => $this->executed_at?->toIso8601String(),
            'cancelled_by_user_id' => $this->cancelled_by_user_id,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'changes' => SalaryChangeResource::collection($this->whenLoaded('changes')),
        ];
    }
}
