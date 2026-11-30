<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RepaymentPlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'financial_request_id' => $this->financial_request_id,
            'liability_id' => $this->liability_id,
            'first_installment_date' => $this->first_installment_date?->toDateString(),
            'installment_count' => $this->installment_count,
            'installment_amount' => $this->installment_amount,
            'currency' => $this->currency,
            'status' => $this->status?->value,
            'started_at' => $this->started_at?->toIso8601String(),
            'installments' => RepaymentInstallmentResource::collection($this->whenLoaded('installments')),
        ];
    }
}
