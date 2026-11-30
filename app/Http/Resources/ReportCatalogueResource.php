<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One catalogue entry: a report the caller may run. $this->resource is the array built by the controller. */
class ReportCatalogueResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'key' => $this->resource['key'],
            'requires_period' => $this->resource['requires_period'],
            'group_columns' => $this->resource['group_columns'],
            'metrics' => $this->resource['metrics'],
            'can_export' => $this->resource['can_export'],
        ];
    }
}
