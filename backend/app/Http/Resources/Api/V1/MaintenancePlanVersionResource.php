<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MaintenancePlanVersionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'plan_id' => $this->plan_id,
            'service_name' => $this->service_name,
            'effective_from' => $this->effective_from->toDateString(),
            'interval_km' => $this->interval_km,
            'interval_months' => $this->interval_months,
            'interval_hours' => $this->interval_hours,
            'warning_km' => $this->warning_km,
            'warning_days' => $this->warning_days,
            'warning_hours' => $this->warning_hours,
            'trigger_logic' => 'OR',
            'cycle_application' => 'next_cycle_only',
            'published_by' => $this->published_by,
            'published_at' => $this->published_at->toIso8601String(),
            'reason' => $this->reason,
        ];
    }
}
