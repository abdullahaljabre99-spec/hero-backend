<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OvertimeRuleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'minimum_overtime_minutes' => (int) $this->minimum_overtime_minutes,
            'maximum_overtime_minutes_per_assignment' => $this->maximum_overtime_minutes_per_assignment,
            'maximum_overtime_minutes_per_day' => $this->maximum_overtime_minutes_per_day,
            'maximum_overtime_minutes_per_month' => $this->maximum_overtime_minutes_per_month,
            'rounding_increment_minutes' => (int) $this->rounding_increment_minutes,
            'rounding_method' => $this->rounding_method,
            'normal_calculation_rate' => (float) $this->normal_calculation_rate,
            'holiday_calculation_rate' => (float) $this->holiday_calculation_rate,
            'night_calculation_rate' => (float) $this->night_calculation_rate,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
