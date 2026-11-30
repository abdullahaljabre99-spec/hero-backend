<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExchangeRateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_currency' => $this->source_currency,
            'target_currency' => $this->target_currency,
            'rate' => $this->rate,
            'effective_date' => $this->effective_date?->toDateString(),
            'source_reference' => $this->source_reference,
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
