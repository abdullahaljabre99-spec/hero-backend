<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'payroll_component_id' => $this->payroll_component_id,
            'description' => $this->description,
            'direction' => $this->direction,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'amount_in_period_currency' => $this->amount_in_period_currency,
            'exchange_rate' => $this->exchange_rate,
            'exchange_rate_source' => $this->exchange_rate_source,
            'calculation_metadata' => $this->calculation_metadata,
        ];
    }
}
