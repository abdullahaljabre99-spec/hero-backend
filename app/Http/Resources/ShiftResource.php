<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShiftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'name' => $this->name,
            'code' => $this->code,
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'break_minutes' => $this->break_minutes,
            'workdays' => $this->workdays,
            'grace_period_minutes' => $this->grace_period_minutes,
            'late_threshold_minutes' => $this->late_threshold_minutes,
            'early_exit_threshold_minutes' => $this->early_exit_threshold_minutes,
            'is_night_shift' => $this->is_night_shift,
            'overtime_allowed_after_minutes' => $this->overtime_allowed_after_minutes,
            'planned_hours' => $this->planned_hours,
            'overtime_start_minutes' => $this->overtime_start_minutes,
            'night_rules' => $this->night_rules,
            'overtime_rules' => $this->overtime_rules,
            'status' => $this->status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
