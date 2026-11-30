<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollComponentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'name' => $this->name,
            'code' => $this->code,
            'type' => $this->type?->value,
            'amount_type' => $this->amount_type?->value,
            'category' => $this->category,
            'fixed_amount' => $this->fixed_amount,
            'percentage_value' => $this->percentage_value,
            'currency' => $this->currency,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'show_on_payslip' => (bool) $this->show_on_payslip,
            'affects_gross' => (bool) $this->affects_gross,
            'affects_net' => (bool) $this->affects_net,
            'status' => $this->status,
            'employee_ids' => $this->employee_ids ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
