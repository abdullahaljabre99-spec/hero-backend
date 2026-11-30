<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceCorrectionRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee
                ? trim($this->employee->first_name.' '.$this->employee->last_name)
                : null,
            'employee_number' => $this->employee?->employee_number,
            'branch_id' => $this->employee?->branch_id,
            'employee' => $this->whenLoaded('employee', fn () => [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'first_name' => $this->employee->first_name,
                'last_name' => $this->employee->last_name,
                'branch_id' => $this->employee->branch_id,
            ]),
            'date' => $this->date?->toDateString(),
            'correction_type' => $this->correction_type,
            'target_movement_id' => $this->target_movement_id,
            'target_movement' => $this->whenLoaded('targetMovement', fn () => $this->targetMovement ? [
                'occurred_at' => $this->targetMovement->occurred_at?->toISOString(),
                'movement_type' => $this->targetMovement->movement_type,
                'device_name' => $this->targetMovement->device?->name,
            ] : null),
            'new_time' => $this->new_time,
            'reason' => $this->reason,
            'notes' => $this->notes,
            'status' => $this->status,
            'requested_by_user_id' => $this->requested_by_user_id,
            'decided_by_user_id' => $this->decided_by_user_id,
            'decided_at' => $this->decided_at,
            'decision_reason' => $this->decision_reason,
            'created_at' => $this->created_at,
        ];
    }
}
