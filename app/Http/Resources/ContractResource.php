<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContractResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'contract_type' => $this->contract_type,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'salary_amount' => $this->salary_amount,
            'salary_currency' => $this->salary_currency,
            'status' => $this->status?->value,
            'file_reference' => $this->file_reference,
            'notes' => $this->notes,
            'replaced_by_contract_id' => $this->replaced_by_contract_id,
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
