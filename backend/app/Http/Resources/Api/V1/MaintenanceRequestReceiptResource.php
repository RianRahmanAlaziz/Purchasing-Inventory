<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MaintenanceRequestReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'request_no' => $this->request_no,
            'source_system' => $this->source_system,
            'reported_at' => $this->reported_at
                ->toISOString(),
            'created_at' => $this->created_at
                ->toISOString(),
        ];
    }
}
