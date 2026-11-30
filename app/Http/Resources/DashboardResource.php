<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DashboardResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'data' => [
                'indicators' => $this->resource['indicators'],
                'unavailable' => $this->resource['unavailable'],
            ],
            'meta' => ['filters' => $this->resource['filters']],
        ];
    }
}
