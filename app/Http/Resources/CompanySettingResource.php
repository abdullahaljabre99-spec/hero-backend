<?php

namespace App\Http\Resources;

use App\Domain\Company\Models\CompanySetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CompanySetting */
class CompanySettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'company_id' => $this->company_id,
            'timezone' => $this->timezone,
            'locale' => $this->locale,
            'date_format' => $this->date_format,
            'time_format' => $this->time_format,
            'default_currency' => $this->default_currency,
            'fiscal_year_start_month' => $this->fiscal_year_start_month,
            'fiscal_year_start_day' => $this->fiscal_year_start_day,
            'updated_at' => $this->updated_at,
        ];
    }
}
