<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The current operational slice accepts only validated linked draft/assigned WOs.
 * Keep the resource explicit; never serialize the underlying model or ledger.
 */
final class MaintenanceWorkOrderResource extends JsonResource
{
    public function __construct($resource, private readonly bool $detail = false)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $wo = $this->resource;
        $at = CarbonImmutable::now('UTC');
        $parent = $wo->request()->first();
        $state = $parent === null ? null : app(ResolveMaintenanceRequestState::class)->resolve($parent, $at);
        // Request projection already validates the linked WO state, exact
        // conversion event, snapshot and absence of other linked headers.
        // A standalone WO has no authorized creation workflow in this slice.
        $woState = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at);
        $valid = $state !== null
            && $state['status'] === 'converted_to_work_order'
            && in_array($woState['status'], ['draft', 'assigned'], true)
            && $wo->work_type === 'corrective'
            && $parent->source_system === 'local'
            && $parent->requester_id !== null
            && (int) $parent->requester_id === (int) $parent->recorded_by;

        $data = [
            'id' => (int) $wo->id,
            'work_order_no' => $wo->work_order_no,
            'status' => $valid ? $woState['status'] : 'unknown',
            'status_reason_code' => $valid ? 'recorded_history' : 'work_order_history_inconsistent',
            'sequence_no' => $valid ? $woState['sequence_no'] : null,
            'assignee_id' => $valid ? $woState['assignee_id'] : null,
            'planned_at' => $valid ? $woState['planned_at'] : null,
            'execution_mode' => $valid ? $woState['execution_mode'] : null,
            'assigned_at' => $valid ? $woState['assigned_at'] : null,
            'request_id' => $valid ? (int) $wo->request_id : null,
            'asset_id' => $valid ? (int) $wo->asset_id : null,
            'company_id' => $valid ? (int) $wo->company_id : null,
            'work_type' => $valid ? $wo->work_type : null,
            'created_at' => $valid ? $wo->created_at->toISOString() : null,
        ];

        if ($this->detail) {
            $data['scope_description'] = $valid ? $wo->scope_description : null;
        }

        return $data;
    }
}
