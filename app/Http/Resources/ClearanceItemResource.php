<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClearanceItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'termination_case_id' => $this->termination_case_id,
            'clearance_item_definition_id' => $this->clearance_item_definition_id,
            'name' => $this->name,
            'category' => $this->category,
            'is_required' => $this->is_required,
            'required_document_type_id' => $this->required_document_type_id,
            'responsible_user_id' => $this->responsible_user_id,
            'status' => $this->status?->value,
            'notes' => $this->notes,
            'resolved_on' => $this->resolved_on?->toDateString(),
            'resolved_by_user_id' => $this->resolved_by_user_id,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'deduction_amount' => $this->deduction_amount,
            'deduction_currency' => $this->deduction_currency,
            'supporting_document_id' => $this->supporting_document_id,
            'supporting_reference' => $this->supporting_reference,
        ];
    }
}
