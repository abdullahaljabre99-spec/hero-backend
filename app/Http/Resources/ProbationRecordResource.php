<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProbationRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee
                ? trim($this->employee->first_name.' '.$this->employee->last_name)
                : null,
            'employee_number' => $this->employee?->employee_number,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'start_date' => $this->start_date?->toDateString(),
            'planned_end_date' => $this->planned_end_date?->toDateString(),
            'actual_end_date' => $this->actual_end_date?->toDateString(),
            'status' => $this->status?->value,
            'decided_by_user_id' => $this->decided_by_user_id,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_notes' => $this->decision_notes,
            'termination_effective_date' => $this->termination_effective_date?->toDateString(),
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
