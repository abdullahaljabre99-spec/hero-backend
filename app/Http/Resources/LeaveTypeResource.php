<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'name' => $this->name,
            'code' => $this->code,
            'description' => $this->description,
            'is_paid' => (bool) $this->is_paid,
            'deducts_balance' => (bool) $this->deducts_balance,
            'annual_entitlement_days' => (float) $this->annual_entitlement_days,
            'tenure_entitlement_rules' => $this->tenure_entitlement_rules ?? [],
            'accrual_method' => $this->accrual_method,
            'carryover_rule' => $this->carryover_rule,
            'carryover_max_days' => $this->carryover_max_days !== null ? (float) $this->carryover_max_days : null,
            'minimum_request_days' => (float) $this->minimum_request_days,
            'maximum_request_days' => $this->maximum_request_days !== null ? (float) $this->maximum_request_days : null,
            'half_day_allowed' => (bool) $this->half_day_allowed,
            'hourly_allowed' => (bool) $this->hourly_allowed,
            'hours_per_day' => (float) $this->hours_per_day,
            'attachment_required' => (bool) $this->attachment_required,
            'allowed_during_probation' => (bool) $this->allowed_during_probation,
            'eligible_employee_categories' => $this->eligible_employee_categories,
            'workflow_operation_code' => $this->workflow_operation_code,
            'affects_payroll' => (bool) $this->affects_payroll,
            'affects_attendance' => (bool) $this->affects_attendance,
            'renewal_behavior' => $this->renewal_behavior,
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
