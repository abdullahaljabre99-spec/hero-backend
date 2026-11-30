<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollEmployeeRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'payroll_period_id' => $this->payroll_period_id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'currency' => $this->currency,
            'base_salary_amount' => $this->base_salary_amount,
            'allowances_total' => $this->allowances_total,
            'overtime_total' => $this->overtime_total,
            'incentives_total' => $this->incentives_total,
            'commissions_total' => $this->commissions_total,
            'other_additions_total' => $this->other_additions_total,
            'deductions_total' => $this->deductions_total,
            'advances_total' => $this->advances_total,
            'loans_total' => $this->loans_total,
            'gross_amount' => $this->gross_amount,
            'net_amount' => $this->net_amount,
            'calculation_version' => (int) $this->calculation_version,
            'status' => $this->status?->value,
            'calculated_at' => $this->calculated_at?->toIso8601String(),
            'lines' => PayrollLineResource::collection($this->whenLoaded('lines')),
            'warnings' => PayrollWarningResource::collection($this->whenLoaded('warnings')),
        ];
    }
}
