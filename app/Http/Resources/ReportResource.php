<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One page of a report. The resource is a plain array built by the controller
 * ({rows, totals, meta}); the envelope is explicit, so wrapping is disabled.
 */
class ReportResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'data' => $this->resource['rows'],
            'totals' => $this->resource['totals'],
            'meta' => $this->resource['meta'],
        ];
    }
}
