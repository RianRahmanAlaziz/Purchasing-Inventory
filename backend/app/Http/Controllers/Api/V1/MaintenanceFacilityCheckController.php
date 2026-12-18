<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\ManageMaintenanceFacilityChecks;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class MaintenanceFacilityCheckController extends Controller
{
    public function __construct(
        private readonly ManageMaintenanceFacilityChecks $action
    ) {}

    public function index(Request $request): JsonResponse
    {
        $result = $this->action->index($request->validate([
            'company_id' => ['required', 'integer', 'min:1'],
            'check_type' => ['sometimes', 'in:cleanliness,building_condition'],
            'status' => ['sometimes', 'in:scheduled,completed,cancelled'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]), $request->user());

        return ApiResponse::success(
            $result['data'],
            meta: ['pagination' => $result['pagination']]
        )->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $check): JsonResponse
    {
        return ApiResponse::success(
            $this->action->show($check, $request->user())
        )->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireBody($request);

        return $this->respond(
            $this->action->schedule($request->all(), $request->user())
        );
    }

    public function complete(Request $request, int $check): JsonResponse
    {
        $this->requireBody($request);

        return $this->respond(
            $this->action->complete($check, $request->all(), $request->user())
        );
    }

    public function cancel(Request $request, int $check): JsonResponse
    {
        $this->requireBody($request);

        return $this->respond(
            $this->action->cancel($check, $request->all(), $request->user())
        );
    }

    public function followup(Request $request, int $check): JsonResponse
    {
        $this->requireBody($request);

        try {
            return $this->respond(
                $this->action->followup($check, $request->all(), $request->user())
            );
        } catch (MaintenanceRequestConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    private function respond(array $result): JsonResponse
    {
        return ApiResponse::success(
            $result['data'],
            status: $result['replayed'] ? 200 : 201,
            meta: ['replayed' => $result['replayed']]
        )->header('Cache-Control', 'private, no-store');
    }

    private function requireBody(Request $request): void
    {
        if ($request->query() !== []) {
            throw ValidationException::withMessages([
                'query' => 'Gunakan request body.',
            ]);
        }
    }
}
