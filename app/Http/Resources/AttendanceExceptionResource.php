<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceExceptionResource extends JsonResource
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
            'branch_name' => $this->employee?->branch?->name,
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
            ]),
            'date' => $this->date?->toDateString(),
            'attendance_daily_result_id' => $this->attendance_daily_result_id,
            'exception_type' => $this->exception_type,
            'status' => $this->status,
            'details' => $this->details,
            'resolved_by_user_id' => $this->resolved_by_user_id,
            'resolved_by_name' => $this->resolvedBy?->name,
            'resolved_at' => $this->resolved_at,
            'resolution_note' => $this->resolution_note,
            'created_at' => $this->created_at,
        ];
    }
}
