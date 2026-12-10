<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MaintenanceVehicleExemptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vehicle_profile_id' => $this->vehicle_profile_id,
            'from_date' => $this->from_date->toDateString(),
            'to_date' => $this->to_date->toDateString(),
            'status' => $this->status,
            'reason' => $this->reason,
            'requested_by' => $this->requested_by,
            'requested_at' => $this->requested_at->toIso8601String(),
            'decided_by' => $this->decided_by,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_reason' => $this->decision_reason,
            ...($this->resource->relationLoaded('events') ? [
                'events' => $this->events->map(static fn ($event) => $event->only([
                    'id', 'actor_id', 'action', 'before_payload', 'after_payload', 'reason', 'created_at',
                ]))->values()->all(),
            ] : []),
        ];
    }
}
