<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollManualAdjustmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'payroll_period_id' => $this->payroll_period_id,
            'payroll_employee_record_id' => $this->payroll_employee_record_id,
            'previous_value' => $this->previous_value,
            'new_value' => $this->new_value,
            'delta' => $this->delta,
            'direction' => $this->direction,
            'reason' => $this->reason,
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
