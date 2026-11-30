<?php

namespace App\Http\Resources;

use App\Domain\Overtime\Enums\OvertimeAssignmentStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OvertimeAssignmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_id' => $this->employee_id,
            'date' => $this->date?->toDateString(),
            'task' => $this->task,
            'reason' => $this->reason,
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'expected_minutes' => (int) $this->expected_minutes,
            'expected_hours' => number_format($this->expected_minutes / 60, 2, '.', ''),
            'notes' => $this->notes,
            'attachment_path' => $this->attachment_path,
            'status' => $this->status instanceof OvertimeAssignmentStatus ? $this->status->value : $this->status,
            'assigned_by_user_id' => $this->assigned_by_user_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'decided_by_user_id' => $this->decided_by_user_id,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_reason' => $this->decision_reason,
            'cancelled_by_user_id' => $this->cancelled_by_user_id,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'result' => new OvertimeResultResource($this->whenLoaded('result')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'employee' => $this->whenLoaded('employee', fn () => $this->employee === null ? null : [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'first_name' => $this->employee->first_name,
                'last_name' => $this->employee->last_name,
                'branch_id' => $this->employee->branch_id,
                'branch' => $this->employee->branch?->only(['id', 'name']),
                'department_id' => $this->employee->department_id,
            ]),
        ];
    }
}
