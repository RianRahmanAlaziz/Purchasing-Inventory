<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\DecideMaintenanceVehicleLoan;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class MaintenanceVehicleLoanDecisionController extends Controller
{
    public function approve(Request $request, string $loan, DecideMaintenanceVehicleLoan $action): JsonResponse
    { return $this->decide($request, $loan, 'approve', $action); }
    public function reject(Request $request, string $loan, DecideMaintenanceVehicleLoan $action): JsonResponse
    { return $this->decide($request, $loan, 'reject', $action); }
    public function cancel(Request $request, string $loan, DecideMaintenanceVehicleLoan $action): JsonResponse
    { return $this->decide($request, $loan, 'cancel', $action); }

    private function decide(Request $request, string $loan, string $command, DecideMaintenanceVehicleLoan $action): JsonResponse
    {
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => 'Gunakan request body.']);
        }
        $data = OperationalCalendarInput::validate($request->all(), [
            'expected_sequence_no' => ['required', 'integer', 'between:0,1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        if (! is_int($data['expected_sequence_no'])) {
            throw ValidationException::withMessages(['expected_sequence_no' => 'Gunakan integer JSON.']);
        }
        $result = $action->execute((int) $loan, $command, $data['expected_sequence_no'], $data['reason'], $data['idempotency_key'], $request->user());
        $event = $result['event'];
        return ApiResponse::success(['id' => (int) $event->id, 'loan_id' => (int) $event->vehicle_loan_id,
            'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'status' => $event->to_status,
            'actor_id' => (int) $event->actor_id, 'reason' => $event->reason, 'created_at' => $event->created_at->toISOString()],
            status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
    }
}
