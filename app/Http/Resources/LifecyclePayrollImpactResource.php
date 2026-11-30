<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LifecyclePayrollImpactResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'payroll_period_id' => $this->payroll_period_id,
            'retroactive_adjustment_id' => $this->retroactive_adjustment_id,
            'salary_currency' => $this->salary_currency,
            'old_salary' => $this->old_salary,
            'new_salary' => $this->new_salary,
            'period_currency' => $this->period_currency,
            'fraction' => $this->fraction,
            'amount' => $this->amount,
            'direction' => $this->direction,
        ];
    }
}
