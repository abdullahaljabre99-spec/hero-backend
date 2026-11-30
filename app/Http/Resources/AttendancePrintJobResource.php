<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Deliberately exposes no movement payload and no receipt content. */
class AttendancePrintJobResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'raw_movement_id' => $this->raw_movement_id,
            'printer_id' => $this->printer_id,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'max_attempts' => $this->max_attempts,
            'next_attempt_at' => $this->next_attempt_at,
            'printed_at' => $this->printed_at,
            'last_error_code' => $this->last_error_code,
            'last_error' => $this->last_error,
            'manual_retries' => $this->manual_retries,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
