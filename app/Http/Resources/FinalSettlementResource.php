<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinalSettlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'termination_case_id' => $this->termination_case_id,
            'employee_id' => $this->employee_id,
            'status' => $this->status?->value,
            'currency' => $this->currency,
            'calculation_version' => $this->calculation_version,
            'calculation_context' => [
                'salary_from_date' => $this->salary_from_date?->toDateString(),
                'salary_to_date' => $this->salary_to_date?->toDateString(),
                'window_days' => $this->window_days,
                'standard_month_days' => $this->standard_month_days,
                'daily_rate' => $this->daily_rate,
            ],
            'total_dues' => $this->total_dues,
            'total_deductions' => $this->total_deductions,
            'net_amount' => $this->net_amount,
            'payable_amount' => $this->payable_amount,
            'shortfall_amount' => $this->shortfall_amount,
            'payment_reference' => $this->payment_reference,
            'workflow_instance_id' => $this->workflow_instance_id,
            'calculated_by_user_id' => $this->calculated_by_user_id,
            'calculated_at' => $this->calculated_at?->toIso8601String(),
            'hr_reviewed_by_user_id' => $this->hr_reviewed_by_user_id,
            'hr_reviewed_at' => $this->hr_reviewed_at?->toIso8601String(),
            'finance_reviewed_by_user_id' => $this->finance_reviewed_by_user_id,
            'finance_reviewed_at' => $this->finance_reviewed_at?->toIso8601String(),
            'approved_by_user_id' => $this->approved_by_user_id,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'paid_by_user_id' => $this->paid_by_user_id,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'closed_by_user_id' => $this->closed_by_user_id,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'decision_reason' => $this->decision_reason,
            'lines' => FinalSettlementLineResource::collection($this->whenLoaded('currentLines')),
        ];
    }
}
