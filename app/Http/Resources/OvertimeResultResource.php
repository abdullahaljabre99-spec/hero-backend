<?php

namespace App\Http\Resources;

use App\Domain\Overtime\Enums\OvertimeResultStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OvertimeResultResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'overtime_assignment_id' => $this->overtime_assignment_id,
            'employee_id' => $this->employee_id,
            'date' => $this->date?->toDateString(),
            'shift_id' => $this->shift_id,
            'attendance_daily_result_id' => $this->attendance_daily_result_id,
            'expected_minutes' => (int) $this->expected_minutes,
            'expected_hours' => number_format($this->expected_minutes / 60, 2, '.', ''),
            'actual_minutes' => $this->actual_minutes !== null ? (int) $this->actual_minutes : null,
            'actual_hours' => $this->actual_minutes !== null ? number_format($this->actual_minutes / 60, 2, '.', '') : null,
            'approved_minutes' => $this->approved_minutes !== null ? (int) $this->approved_minutes : null,
            'approved_hours' => $this->approved_minutes !== null ? number_format($this->approved_minutes / 60, 2, '.', '') : null,
            'day_type' => $this->day_type,
            'calculation_method' => $this->calculation_method,
            'calculation_version' => (int) $this->calculation_version,
            'status' => $this->status instanceof OvertimeResultStatus ? $this->status->value : $this->status,
            'calculated_at' => $this->calculated_at?->toIso8601String(),
            'hours_decided_by_user_id' => $this->hours_decided_by_user_id,
            'hours_decided_at' => $this->hours_decided_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'payroll_ready_at' => $this->payroll_ready_at?->toIso8601String(),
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
            'assignment' => $this->whenLoaded('assignment', fn () => $this->assignment === null ? null : [
                'id' => $this->assignment->id,
                'task' => $this->assignment->task,
                'reason' => $this->assignment->reason,
                'start_time' => $this->assignment->start_time,
                'end_time' => $this->assignment->end_time,
                'expected_minutes' => (int) $this->assignment->expected_minutes,
            ]),
        ];
    }
}
