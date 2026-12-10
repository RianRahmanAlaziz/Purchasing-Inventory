<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\PublishMaintenancePlan;
use App\Domain\Maintenance\Exceptions\ServiceEvidenceConflict;
use App\Domain\Maintenance\Models\MaintenancePlan;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\SaveMaintenancePlanRequest;
use App\Http\Resources\Api\V1\MaintenancePlanVersionResource;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class MaintenancePlanController extends Controller
{
    public function index(Request $request, MaintenanceVehicleProfile $profile): JsonResponse
    {
        Gate::authorize('viewMaintenancePlans', $profile);
        $filters = $this->filters($request);
        $at = CarbonImmutable::now('UTC');
        $today = $at->setTimezone('Asia/Jakarta')->toDateString();
        // Avoid loading unbounded version history into each list row.
        $page = $profile->maintenancePlans()->withCount('versions')
            ->with('openCycle:id,plan_id,plan_version_id,baseline_service_id,open_slot')
            ->paginate((int) ($filters['per_page'] ?? 15));
        $rows = $page->getCollection()->map(function (MaintenancePlan $plan) use ($request, $at, $today): array {
            $effective = $plan->versions()->where('effective_from', '<=', $today)
                ->where('published_at', '<=', $at->toDateTimeString())->first();

            return [
                'id' => $plan->id,
                'vehicle_profile_id' => $plan->vehicle_profile_id,
                'service_code' => $plan->service_code,
                'created_by' => $plan->created_by,
                'created_at' => $plan->created_at->toIso8601String(),
                'versions_count' => $plan->versions_count,
                'effective_version' => $effective === null ? null : (new MaintenancePlanVersionResource($effective))->toArray($request),
                'open_cycle_id' => $plan->openCycle?->id,
                'pinned_version_id' => $plan->openCycle?->plan_version_id,
            ];
        })->values()->all();

        return ApiResponse::success($rows, meta: $this->meta($page));
    }

    public function versions(Request $request, MaintenancePlan $plan): JsonResponse
    {
        Gate::authorize('viewMaintenancePlans', $plan->vehicleProfile);
        $filters = $this->filters($request);
        $page = $plan->versions()->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(
            static fn ($version): array => (new MaintenancePlanVersionResource($version))->toArray($request)
        )->values()->all(), meta: $this->meta($page));
    }

    public function store(SaveMaintenancePlanRequest $request, MaintenanceVehicleProfile $profile, PublishMaintenancePlan $action): JsonResponse
    {
        try {
            $version = $action->create((int) $profile->id, $request->validated(), $request->user());

            return ApiResponse::success((new MaintenancePlanVersionResource($version))->toArray($request), 'Maintenance plan dibuat.', 201);
        } catch (ServiceEvidenceConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function publish(SaveMaintenancePlanRequest $request, MaintenancePlan $plan, PublishMaintenancePlan $action): JsonResponse
    {
        try {
            $version = $action->publish((int) $plan->id, $request->validated(), $request->user());

            return ApiResponse::success((new MaintenancePlanVersionResource($version))->toArray($request), 'Versi maintenance plan dipublikasikan.', 201);
        } catch (ServiceEvidenceConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]);
    }

    private function meta(LengthAwarePaginator $page): array
    {
        return ['scope' => 'global_read_provisional', 'pagination' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }
}
