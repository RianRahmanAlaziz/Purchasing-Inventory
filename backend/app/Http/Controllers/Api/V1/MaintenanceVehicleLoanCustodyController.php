<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\ExecuteMaintenanceVehicleLoanCustody;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class MaintenanceVehicleLoanCustodyController extends Controller
{
    public function handover(Request $request, string $loan, ExecuteMaintenanceVehicleLoanCustody $action): JsonResponse
    { return $this->decide($request, $loan, 'handover', $action); }
    public function receiveReturn(Request $request, string $loan, ExecuteMaintenanceVehicleLoanCustody $action): JsonResponse
    { return $this->decide($request, $loan, 'return', $action); }

    private function decide(Request $request, string $loan, string $command, ExecuteMaintenanceVehicleLoanCustody $action): JsonResponse
    {
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => 'Gunakan request body.']);
        }
        $data = OperationalCalendarInput::validate($request->all(), [
            'expected_sequence_no' => ['required', 'integer', 'between:1,2'],
            'odometer_km' => ['required', 'string', 'max:19'],
            'condition_note' => ['required', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        if (! is_int($data['expected_sequence_no'])) {
            throw ValidationException::withMessages(['expected_sequence_no' => 'Gunakan integer JSON.']);
        }
        $result = $action->execute((int) $loan, $command, $data['expected_sequence_no'], $data['reason'], $data['idempotency_key'], $request->user(), $data['odometer_km'], $data['condition_note']);
        $event = $result['event'];
        return ApiResponse::success(['id' => (int) $event->id, 'loan_id' => (int) $event->vehicle_loan_id,
            'sequence_no' => $event->sequence_no, 'event_type' => $event->event_type, 'status' => $event->to_status,
            'actor_id' => (int) $event->actor_id, 'reason' => $event->reason, 'odometer_km' => $event->odometer_km, 'condition_note' => $event->condition_note, 'created_at' => $event->created_at->toISOString()],
            status: $result['replayed'] ? 200 : 201, meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
    }
}
