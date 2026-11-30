<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceDailyResultResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'employee_id' => $this->employee_id,
            'date' => $this->date?->toDateString(),
            'shift_id' => $this->shift_id,
            'first_in' => $this->first_in,
            'first_out' => $this->first_out,
            'second_in' => $this->second_in,
            'second_out' => $this->second_out,
            'work_minutes' => $this->work_minutes,
            'late_minutes' => $this->late_minutes,
            'early_exit_minutes' => $this->early_exit_minutes,
            'overtime_candidate_minutes' => $this->overtime_candidate_minutes,
            'day_status' => $this->day_status,
            'conflict_status' => $this->conflict_status,
            'calculation_version' => $this->calculation_version,
            'calculated_at' => $this->calculated_at,
            'employee' => $this->whenLoaded('employee', fn () => [
                'id' => $this->employee->id,
                'employee_number' => $this->employee->employee_number,
                'first_name' => $this->employee->first_name,
                'last_name' => $this->employee->last_name,
                'branch_id' => $this->employee->branch_id,
                'branch' => $this->employee->branch ? [
                    'id' => $this->employee->branch->id,
                    'name' => $this->employee->branch->name,
                ] : null,
                'department_id' => $this->employee->department_id,
                'department' => $this->employee->department ? [
                    'id' => $this->employee->department->id,
                    'name' => $this->employee->department->name,
                ] : null,
            ]),
            'shift' => $this->whenLoaded('shift', fn () => [
                'id' => $this->shift->id,
                'name' => $this->shift->name,
            ]),
        ];
    }
}
