<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;

class LiabilityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $requestModel = $this->source_type === 'financial_request'
            ? FinancialRequest::withoutGlobalScopes()->find($this->source_id)
            : null;
        $type = $requestModel !== null
            ? FinancialRequestType::withoutGlobalScopes()->find($requestModel->financial_request_type_id)
            : null;

        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee ? trim($this->employee->first_name.' '.$this->employee->last_name) : null,
            'employee_number' => $this->employee?->employee_number,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'request_type_name' => $type?->name,
            'request_type_code' => $type?->code,
            'original_amount' => $this->original_amount,
            'paid_amount' => $this->paid_amount,
            'remaining_amount' => $this->remaining_amount,
            'currency' => $this->currency,
            'status' => $this->status?->value,
            'opened_at' => $this->opened_at?->toDateString(),
            'closed_at' => $this->closed_at?->toIso8601String(),
        ];
    }
}
