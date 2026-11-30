<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransferRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'previous_branch_id' => $this->previous_branch_id,
            'new_branch_id' => $this->new_branch_id,
            'previous_department_id' => $this->previous_department_id,
            'new_department_id' => $this->new_department_id,
            'previous_section_id' => $this->previous_section_id,
            'new_section_id' => $this->new_section_id,
            'previous_job_id' => $this->previous_job_id,
            'new_job_id' => $this->new_job_id,
            'previous_manager_id' => $this->previous_manager_id,
            'new_manager_id' => $this->new_manager_id,
            'effective_date' => $this->effective_date?->toDateString(),
            'reason' => $this->reason,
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
        ];
    }
}
