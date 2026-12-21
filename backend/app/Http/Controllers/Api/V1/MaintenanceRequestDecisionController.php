<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\DecideMaintenanceRequest;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MaintenanceRequestDecisionController extends Controller
{
    public function approve(Request $request, string $maintenanceRequest, DecideMaintenanceRequest $action): JsonResponse
    {
        return $this->decide($request, $maintenanceRequest, 'approved', $action);
    }

    public function reject(Request $request, string $maintenanceRequest, DecideMaintenanceRequest $action): JsonResponse
    {
        return $this->decide($request, $maintenanceRequest, 'rejected', $action);
    }

    private function decide(Request $request, string $id, string $decision, DecideMaintenanceRequest $action): JsonResponse
    {
        try {
            $result = $action->execute($id, $decision, $request->all(), $request->user());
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
        ], message: 'Keputusan pengajuan tercatat.', meta: ['replayed' => $result['replayed']])
            ->header('Cache-Control', 'private, no-store');
    }
}
