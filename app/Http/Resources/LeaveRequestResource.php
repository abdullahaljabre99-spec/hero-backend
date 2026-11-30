<?php

namespace App\Http\Resources;

use App\Domain\Leave\Enums\LeaveRequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_id' => $this->employee_id,
            'employee' => $this->whenLoaded('employee', function () {
                $employee = $this->employee;
                if ($employee === null) {
                    return null;
                }

                return [
                    'id' => $employee->id,
                    'employee_number' => $employee->employee_number,
                    'first_name' => $employee->first_name,
                    'last_name' => $employee->last_name,
                    'branch_id' => $employee->branch_id,
                    'branch_name' => $employee->branch?->name,
                    'department_id' => $employee->department_id,
                    'department_name' => $employee->department?->name,
                ];
            }),
            'leave_type_id' => $this->leave_type_id,
            'leave_type' => new LeaveTypeResource($this->whenLoaded('leaveType')),
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'half_day_start' => (bool) $this->half_day_start,
            'half_day_end' => (bool) $this->half_day_end,
            'request_unit' => $this->request_unit ?? 'days',
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'duration_hours' => $this->duration_hours !== null ? (float) $this->duration_hours : null,
            'number_of_days' => (float) $this->number_of_days,
            'balance_before' => $this->balance_before !== null ? (float) $this->balance_before : null,
            'balance_after_projected' => $this->balance_after_projected !== null ? (float) $this->balance_after_projected : null,
            'reason' => $this->reason,
            'attachment_path' => $this->attachment_path,
            'notes' => $this->notes,
            'status' => $this->status instanceof LeaveRequestStatus ? $this->status->value : $this->status,
            'submitted_by_user_id' => $this->submitted_by_user_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'decided_by_user_id' => $this->decided_by_user_id,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_reason' => $this->decision_reason,
            'cancelled_by_user_id' => $this->cancelled_by_user_id,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'workflow_instance' => $this->whenLoaded('workflowInstance', function () {
                $workflow = $this->workflowInstance;
                if ($workflow === null) {
                    return null;
                }

                return [
                    'status' => $workflow->status->value,
                    'current_step_order' => $workflow->current_step_order,
                    'steps' => $workflow->steps->map(fn ($step) => [
                        'step_order' => $step->step_order,
                        'name' => $step->name,
                        'status' => $step->status->value,
                        'resolved_approver_user_id' => $step->resolved_approver_user_id,
                        'resolved_approver_name' => $step->resolvedApprover?->name,
                        'acted_by' => $step->acted_by,
                        'acted_at' => $step->acted_at?->toIso8601String(),
                    ]),
                ];
            }),
            'attendance_effect_applied' => (bool) $this->attendance_effect_applied,
            'attendance_effect_applied_at' => $this->attendance_effect_applied_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
