<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\AssignMaintenanceWorkOrder;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MaintenanceWorkOrderAssignmentController extends Controller
{
    public function assign(Request $request, string $maintenanceWorkOrder, AssignMaintenanceWorkOrder $action): JsonResponse
    {
        return $this->record($request, $maintenanceWorkOrder, $action, 'assign');
    }

    public function reassign(Request $request, string $maintenanceWorkOrder, AssignMaintenanceWorkOrder $action): JsonResponse
    {
        return $this->record($request, $maintenanceWorkOrder, $action, 'reassign');
    }

    private function record(Request $request, string $id, AssignMaintenanceWorkOrder $action, string $operation): JsonResponse
    {
        try {
            $result = $action->execute($id, $operation, $request->all(), $request->user());
        } catch (MaintenanceRequestConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
        $event = $result['event'];

        return ApiResponse::success([
            'work_order_id' => (int) $event->work_order_id,
            'sequence_no' => $event->sequence_no,
            'event_type' => $event->event_type,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'assignee_id' => (int) $event->assignee_id,
            'planned_at' => $event->planned_at->toISOString(),
            'execution_mode' => $event->execution_mode,
            'created_at' => $event->created_at->toISOString(),
        ], message: 'Penugasan Work Order tercatat.', meta: ['replayed' => $result['replayed']])
            ->header('Cache-Control', 'private, no-store');
    }
}
