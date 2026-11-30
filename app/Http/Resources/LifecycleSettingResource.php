<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LifecycleSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'contract_expiry_warning_days' => $this->contract_expiry_warning_days,
            'document_expiry_warning_days' => $this->document_expiry_warning_days,
            'probation_warning_days' => $this->probation_warning_days,
            'probation_default_duration_days' => $this->probation_default_duration_days,
            'allow_probation_termination' => $this->allow_probation_termination,
        ];
    }
}
