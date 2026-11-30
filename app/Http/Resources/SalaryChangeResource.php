<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SalaryChangeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'salary_change_request_id' => $this->salary_change_request_id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'currency' => $this->currency,
            'old_salary' => $this->old_salary,
            'new_salary' => $this->new_salary,
            'percentage' => $this->percentage,
            'effective_date' => $this->effective_date?->toDateString(),
            'status' => $this->status,
            'executed_at' => $this->executed_at?->toIso8601String(),
        ];
    }
}
