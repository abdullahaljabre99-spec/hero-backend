<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinalSettlementLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'calculation_version' => $this->calculation_version,
            'direction' => $this->direction,
            'category' => $this->category,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'source_amount' => $this->source_amount,
            'source_currency' => $this->source_currency,
            'exchange_rate' => $this->exchange_rate,
            'exchange_rate_source' => $this->exchange_rate_source,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'basis' => $this->basis,
            'is_manual' => $this->is_manual,
        ];
    }
}
