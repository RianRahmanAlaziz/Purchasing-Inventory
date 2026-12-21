<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\VerifyMaintenanceWorkOrder;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MaintenanceWorkOrderVerificationController extends Controller
{
    public function returnForRework(Request $request, string $maintenanceWorkOrder, VerifyMaintenanceWorkOrder $action): JsonResponse
    {
        return $this->record($request, $maintenanceWorkOrder, $action, 'return_for_rework');
    }

    public function close(Request $request, string $maintenanceWorkOrder, VerifyMaintenanceWorkOrder $action): JsonResponse
    {
        return $this->record($request, $maintenanceWorkOrder, $action, 'close');
    }

    private function record(Request $request, string $id, VerifyMaintenanceWorkOrder $action, string $operation): JsonResponse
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
            'created_at' => $event->created_at->toISOString(),
            'request_status' => $event->event_type === 'close' ? 'closed' : 'converted_to_work_order',
        ], message: 'Verifikasi Work Order tercatat.', meta: ['replayed' => $result['replayed']])
            ->header('Cache-Control', 'private, no-store');
    }
}
