<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceMeterReadingEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MaintenanceMeterReadingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vehicle_profile_id' => $this->vehicle_profile_id,
            'meter_type' => $this->meter_type,
            'reading_value' => $this->reading_value,
            'measured_at' => $this->measured_at?->toIso8601String(),
            'source' => $this->source,
            'notes' => $this->notes,
            'recorded_by' => $this->recorded_by,
            'corrected_by' => $this->corrected_by,
            'corrected_at' => $this->corrected_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            ...($this->resource->relationLoaded('events') ? [
                'events' => $this->events->map(static fn (MaintenanceMeterReadingEvent $event): array => [
                    'id' => $event->id,
                    'action' => $event->action,
                    'changed_by' => $event->changed_by,
                    'before_value' => $event->before_value,
                    'after_value' => $event->after_value,
                    'reason' => $event->reason,
                    'created_at' => $event->created_at?->toIso8601String(),
                ])->values()->all(),
            ] : []),
        ];
    }
}
