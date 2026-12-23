<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\SaveVehicleExemption;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceVehicleExemption;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\DecideVehicleExemptionRequest;
use App\Http\Requests\V1\Maintenance\StoreVehicleExemptionRequest;
use App\Http\Resources\Api\V1\MaintenanceVehicleExemptionResource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class MaintenanceVehicleExemptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', MaintenanceVehicleExemption::class);
        $filters = $request->validate([
            'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in(MaintenanceVehicleExemption::STATUSES)],
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = MaintenanceVehicleExemption::query();
        $allowed = app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['company_id']) ? (int) $filters['company_id'] : null);
        $query->whereHas('vehicleProfile.asset', fn ($asset) => $asset->whereIn('company_id', $allowed));
        foreach (['vehicle_profile_id', 'status'] as $key) {
            if (isset($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }
        if (isset($filters['company_id'])) {
            $query->whereHas('vehicleProfile.asset', fn ($q) => $q->where('company_id', $filters['company_id']));
        }
        if (isset($filters['date'])) {
            $query->where('from_date', '<=', $filters['date'])->where('to_date', '>=', $filters['date']);
        }
        $page = $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(
            static fn ($row) => (new MaintenanceVehicleExemptionResource($row))->toArray($request)
        )->values()->all(), meta: ['pagination' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function show(Request $request, MaintenanceVehicleExemption $exemption): JsonResponse
    {
        Gate::authorize('view', $exemption);

        return ApiResponse::success((new MaintenanceVehicleExemptionResource($exemption->load('events')))->toArray($request));
    }

    public function store(StoreVehicleExemptionRequest $request, SaveVehicleExemption $action): JsonResponse
    {
        try {
            $row = $action->request($request->validated(), $request->user());

            return ApiResponse::success((new MaintenanceVehicleExemptionResource($row))->toArray($request), 'Pengajuan pengecualian dibuat.', 201);
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function approve(DecideVehicleExemptionRequest $request, MaintenanceVehicleExemption $exemption, SaveVehicleExemption $action): JsonResponse
    {
        return $this->decision($request, $exemption, $action, true);
    }

    public function reject(DecideVehicleExemptionRequest $request, MaintenanceVehicleExemption $exemption, SaveVehicleExemption $action): JsonResponse
    {
        return $this->decision($request, $exemption, $action, false);
    }

    private function decision(DecideVehicleExemptionRequest $request, MaintenanceVehicleExemption $exemption, SaveVehicleExemption $action, bool $approve): JsonResponse
    {
        try {
            $row = $action->decide((int) $exemption->id, $approve, $request->validated(), $request->user());

            return ApiResponse::success((new MaintenanceVehicleExemptionResource($row))->toArray($request), 'Keputusan pengecualian disimpan.');
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }
}
