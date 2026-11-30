<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SearchResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'data' => [
                'results' => $this->resource['results'],
                'skipped' => $this->resource['skipped'],
            ],
        ];
    }
}
