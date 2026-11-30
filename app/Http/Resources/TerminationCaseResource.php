<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TerminationCaseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'termination_reason_id' => $this->termination_reason_id,
            'reason' => new TerminationReasonResource($this->whenLoaded('reason')),
            'status' => $this->status?->value,
            'request_date' => $this->request_date?->toDateString(),
            'effective_date' => $this->effective_date?->toDateString(),
            'notes' => $this->notes,
            'workflow_instance_id' => $this->workflow_instance_id,
            'employee_status_at_initiation' => $this->employee_status_at_initiation,
            'manager_employee_id' => $this->manager_employee_id,
            'created_by_user_id' => $this->created_by_user_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'rejected_by_user_id' => $this->rejected_by_user_id,
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'cancelled_by_user_id' => $this->cancelled_by_user_id,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'closed_by_user_id' => $this->closed_by_user_id,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'final_employee_status' => $this->final_employee_status,
            'clearance_items' => ClearanceItemResource::collection($this->whenLoaded('clearanceItems')),
            'open_request_conflicts' => TerminationConflictResource::collection($this->whenLoaded('conflicts')),
            'settlement' => new FinalSettlementResource($this->whenLoaded('settlement')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
