<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RetroactiveAdjustmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'original_period_id' => $this->original_period_id,
            'target_open_period_id' => $this->target_open_period_id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'amount' => $this->amount,
            'direction' => $this->direction,
            'currency' => $this->currency,
            'explanation' => $this->explanation,
            'status' => $this->status?->value,
            'created_by_user_id' => $this->created_by_user_id,
            'applied_at' => $this->applied_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
