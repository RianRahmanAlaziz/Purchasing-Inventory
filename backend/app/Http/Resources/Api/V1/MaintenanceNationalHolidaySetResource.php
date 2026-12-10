<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MaintenanceNationalHolidaySetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'year' => $this->year,
            'effective_from' => $this->effective_from->toDateString(),
            'source_reference' => $this->source_reference,
            'verified_complete' => $this->verified_complete,
            'published_by' => $this->published_by,
            'published_at' => $this->published_at->toIso8601String(),
            'reason' => $this->reason,
            ...($this->resource->relationLoaded('holidays') ? [
                'holidays' => $this->holidays->map(static fn ($holiday): array => [
                    'holiday_date' => $holiday->holiday_date->toDateString(),
                    'name' => $holiday->name,
                ])->values()->all(),
            ] : ['holidays_count' => $this->holidays_count]),
        ];
    }
}
