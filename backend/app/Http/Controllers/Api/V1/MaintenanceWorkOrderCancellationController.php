<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\CancelMaintenanceWorkOrder;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MaintenanceWorkOrderCancellationController extends Controller
{
    public function __invoke(Request $request, string $maintenanceWorkOrder, CancelMaintenanceWorkOrder $action): JsonResponse
    {
        try {
            $result = $action->execute($maintenanceWorkOrder, $request->all(), $request->user());
        } catch (MaintenanceRequestConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
        $event = $result['event'];
        return ApiResponse::success([
            'work_order_id' => (int) $event->work_order_id,
            'sequence_no' => $event->sequence_no,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'request_status' => 'approved',
            'request_sequence_no' => $result['request_event']->sequence_no,
            'created_at' => $event->created_at->toISOString(),
        ], message: 'Pembatalan Work Order tercatat.', meta: ['replayed' => $result['replayed']])
            ->header('Cache-Control', 'private, no-store');
    }
}
