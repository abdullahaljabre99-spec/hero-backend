<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveBalanceAccountResource extends JsonResource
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
                    'department_id' => $employee->department_id,
                ];
            }),
            'leave_type_id' => $this->leave_type_id,
            'leave_type' => new LeaveTypeResource($this->whenLoaded('leaveType')),
            'period_year' => $this->period_year,
            'opening_days' => (float) $this->opening_days,
            'entitlement_days' => (float) $this->entitlement_days,
            'earned_days' => (float) $this->earned_days,
            'carried_days' => (float) $this->carried_days,
            'used_days' => (float) $this->used_days,
            'reserved_days' => (float) $this->reserved_days,
            'adjustment_days' => (float) $this->adjustment_days,
            'available_days' => (float) $this->available_days,
        ];
    }
}
