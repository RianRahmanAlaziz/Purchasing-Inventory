<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MaintenanceOperationalCalendarVersionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'calendar_id' => $this->calendar_id,
            'effective_from' => $this->effective_from->toDateString(),
            'working_days' => $this->working_days,
            'published_by' => $this->published_by,
            'published_at' => $this->published_at->toIso8601String(),
            'reason' => $this->reason,
            ...($this->resource->relationLoaded('event') ? ['event' => $this->event?->only([
                'id', 'action', 'actor_id', 'before_payload', 'after_payload', 'reason', 'created_at',
            ])] : []),
        ];
    }
}
