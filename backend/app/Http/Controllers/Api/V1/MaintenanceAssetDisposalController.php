<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\ManageMaintenanceAssetDisposal;
use App\Domain\Maintenance\Models\MaintenanceAssetDisposal;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MaintenanceAssetDisposalController extends Controller
{
    public function index(Request $request, ManageMaintenanceAssetDisposal $action): JsonResponse
    {
        $filters = $request->validate([
            'company_id' => ['required', 'integer', 'min:1'],
            'location_company_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:requested,approved,rejected,cancelled,completed'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $company = (int) $filters['company_id'];
        $location = (int) ($filters['location_company_id'] ?? $company);
        return DB::transaction(function () use ($request, $action, $filters, $company, $location): JsonResponse {
            $action->authorize($request->user(), 'view', $company, $location);
            $query = MaintenanceAssetDisposal::query()->where('company_id', $company)->where('location_company_id', $location);
            if (isset($filters['status'])) {
                $query->where('status', $filters['status']);
            }
            $page = $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15));
            $rows = $page->getCollection()->map(function (MaintenanceAssetDisposal $row) use ($action): array {
                return $row->toArray() + $action->state($row);
            })->all();

            return ApiResponse::success($rows, meta: ['pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            ]])->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    public function show(Request $request, string $disposal, ManageMaintenanceAssetDisposal $action): JsonResponse
    {
        return DB::transaction(function () use ($request, $disposal, $action): JsonResponse {
            $row = MaintenanceAssetDisposal::query()->lockForUpdate()->findOrFail((int) $disposal);
            $action->authorize($request->user(), 'view', (int) $row->company_id, (int) $row->location_company_id);
            $state = $action->state($row);

            return ApiResponse::success($row->load('events')->toArray() + $state)->header('Cache-Control', 'private, no-store');
        }, attempts: 3);
    }

    public function store(Request $request, ManageMaintenanceAssetDisposal $action): JsonResponse
    {
        $this->requireBody($request);
        $result = $action->create($request->all(), $request->user());

        return ApiResponse::success($result['row']->toArray(), status: $result['replayed'] ? 200 : 201,
            meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
    }

    public function transition(Request $request, string $disposal, string $operation, ManageMaintenanceAssetDisposal $action): JsonResponse
    {
        $this->requireBody($request);
        $result = $action->transition((int) $disposal, $operation, $request->all(), $request->user());

        return ApiResponse::success($result['event']->toArray(), status: $result['replayed'] ? 200 : 201,
            meta: ['replayed' => $result['replayed']])->header('Cache-Control', 'private, no-store');
    }

    private function requireBody(Request $request): void
    {
        if ($request->query() !== []) {
            throw ValidationException::withMessages(['query' => 'Gunakan request body.']);
        }
    }
}
