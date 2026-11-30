<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AnnouncementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'audience_type' => $this->audience_type,
            'recipient_count' => $this->recipient_count,
            'audiences' => $this->whenLoaded('audiences', fn () => $this->audiences->map(fn ($a) => array_filter([
                'branch_id' => $a->branch_id, 'department_id' => $a->department_id,
                'section_id' => $a->section_id, 'employee_id' => $a->employee_id,
            ]))->values()),
            'created_by_user_id' => $this->created_by_user_id,
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}
