<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\AccessMaintenanceWorkOrderEvidence;
use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class MaintenanceWorkOrderEvidenceController extends Controller
{
    public function store(Request $request, string $maintenanceWorkOrder, AccessMaintenanceWorkOrderEvidence $action): Response
    {
        Gate::authorize('uploadEvidence', MaintenanceWorkOrder::class);
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => ['Upload hanya menerima request body.']]);
        }
        $data = OperationalCalendarInput::validate($request->all(), [
            'file' => ['required', 'file', 'max:'.(MaintenanceDocumentFile::MAX_BYTES / 1024)],
            'expected_sequence_no' => ['required', 'integer', 'between:1,4294967295'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        try {
            $result = $action->upload($maintenanceWorkOrder, $data['file'], (int) $data['expected_sequence_no'], $data['idempotency_key'], $request->user());

            return ApiResponse::success($action->metadata($result['row']), status: $result['replayed'] ? 200 : 201,
                meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
        } catch (MaintenanceDocumentFileException $exception) {
            return $this->failure($exception);
        }
    }

    public function index(Request $request, string $maintenanceWorkOrder, AccessMaintenanceWorkOrderEvidence $action): Response
    {
        Gate::authorize('viewEvidence', MaintenanceWorkOrder::class);
        $this->assertEmpty($request);
        try {
            $data = $action->listing($maintenanceWorkOrder, $request->user());
            if (count($data) > AccessMaintenanceWorkOrderEvidence::MAX_FILES) {
                return ApiResponse::error('Histori bukti pekerjaan tidak konsisten.', 409)->header('Cache-Control', 'private, no-store');
            }
            return ApiResponse::success($data)->header('Cache-Control', 'private, no-store');
        } catch (MaintenanceDocumentFileException $exception) {
            return $this->failure($exception);
        }
    }

    public function download(Request $request, string $maintenanceWorkOrder, string $evidence, AccessMaintenanceWorkOrderEvidence $action): Response
    {
        Gate::authorize('viewEvidence', MaintenanceWorkOrder::class);
        abort_unless($request->isMethod('GET'), 405, '', ['Allow' => 'GET']);
        $this->assertEmpty($request);
        try {
            return $action->download($maintenanceWorkOrder, $evidence, $request->user());
        } catch (MaintenanceDocumentFileException $exception) {
            return $this->failure($exception);
        }
    }

    private function assertEmpty(Request $request): void
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['input' => ['Endpoint tidak menerima parameter tambahan.']]);
        }
    }

    private function failure(MaintenanceDocumentFileException $exception): Response
    {
        return ApiResponse::error($exception->getMessage(), $exception->httpStatus,
            ['reason_code' => $exception->reasonCode])->header('Cache-Control', 'private, no-store');
    }
}
