<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MaintenanceRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $state = app(
            ResolveMaintenanceRequestState::class
        )->resolve(
            $this->resource,
            CarbonImmutable::now('UTC')
        );

        return [
            'id' => (int) $this->id,
            'request_no' => $this->request_no,
            'source_system' => $this->source_system,

            'status' => $state['status'],
            'status_reason_code' => $state['reason_code'],
            'sequence_no' => $state['sequence_no'],

            'reported_asset_text' =>
            $this->reported_asset_text,

            'description' => $this->description,

            'reported_at' => $this->reported_at
                ->toISOString(),

            'created_at' => $this->created_at
                ->toISOString(),
        ];
    }
}
