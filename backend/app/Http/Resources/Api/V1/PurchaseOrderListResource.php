<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

final class PurchaseOrderListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = (new PurchaseOrderResource($this->resource))
            ->resolve($request);

        // Data lengkap hanya diperlukan pada halaman detail.
        $data = Arr::except($data, [
            'items',
            'taxes',
            'events',
        ]);

        // Pertahankan snapshot perusahaan tanpa logo Base64.
        if (is_array($data['company_snapshot'] ?? null)) {
            unset($data['company_snapshot']['logo']);
        }

        return $data;
    }
}
