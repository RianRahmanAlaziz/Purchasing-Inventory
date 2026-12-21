<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\ConvertMaintenanceRequestToWorkOrder;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MaintenanceRequestConversionController extends Controller
{
    public function __invoke(Request $request, string $maintenanceRequest, ConvertMaintenanceRequestToWorkOrder $action): JsonResponse
    {
        try {
            $result = $action->execute($maintenanceRequest, $request->all(), $request->user());
        } catch (MaintenanceRequestConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
        $event = $result['event'];
        $wo = $result['work_order'];
        return ApiResponse::success([
            'request_id' => (int) $event->request_id,
            'sequence_no' => $event->sequence_no,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'work_order_id' => (int) $wo->id,
            'work_order_no' => $wo->work_order_no,
            'work_order_status' => 'draft',
            'created_at' => $event->created_at->toISOString(),
        ], message: 'Konversi Work Order tercatat.', status: $result['replayed'] ? 200 : 201,
            meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
    }
}
