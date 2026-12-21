<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\ResolveMaintenanceRequestWithoutWorkOrder;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MaintenanceRequestResolutionController extends Controller
{
    public function __invoke(Request $request, string $maintenanceRequest, ResolveMaintenanceRequestWithoutWorkOrder $action): JsonResponse
    {
        try {
            $result = $action->execute($maintenanceRequest, $request->all(), $request->user());
        } catch (MaintenanceRequestConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409)->header('Cache-Control', 'private, no-store');
        }
        $event = $result['event'];

        return ApiResponse::success([
            'request_id' => (int) $event->request_id,
            'sequence_no' => $event->sequence_no,
            'from_status' => $event->from_status,
            'to_status' => $event->to_status,
            'created_at' => $event->created_at->toISOString(),
        ], message: 'Penyelesaian tanpa WO tercatat.', meta: ['replayed' => $result['replayed']])
            ->header('Cache-Control', 'private, no-store');
    }
}
