<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinancialRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'financial_request_type_id' => $this->financial_request_type_id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'reason' => $this->reason,
            'request_date' => $this->request_date?->toDateString(),
            'installments_count' => $this->installments_count,
            'installment_amount' => $this->installment_amount,
            'first_installment_date' => $this->first_installment_date?->toDateString(),
            'attachment_path' => $this->attachment_path,
            'notes' => $this->notes,
            'status' => $this->status?->value,
            'requested_by_user_id' => $this->requested_by_user_id,
            'reviewed_by_user_id' => $this->reviewed_by_user_id,
            'decided_by_user_id' => $this->decided_by_user_id,
            'decision_reason' => $this->decision_reason,
            'disbursed_by_user_id' => $this->disbursed_by_user_id,
            'disbursed_at' => $this->disbursed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
