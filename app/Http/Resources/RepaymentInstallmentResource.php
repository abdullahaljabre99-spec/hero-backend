<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RepaymentInstallmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sequence' => $this->sequence,
            'due_date' => $this->due_date?->toDateString(),
            'expected_amount' => $this->expected_amount,
            'paid_amount' => $this->paid_amount,
            'currency' => $this->currency,
            'payroll_period_id' => $this->payroll_period_id,
            'payroll_line_id' => $this->payroll_line_id,
            'status' => $this->status?->value,
        ];
    }
}
