<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\SaveVehicleOperationalHistory;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceOperationalEnrollment;
use App\Domain\Maintenance\Models\MaintenanceVehiclePicAssignment;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ResolveVehicleOperationalHistory;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\SaveOperationalEnrollmentRequest;
use App\Http\Requests\V1\Maintenance\SaveVehiclePicAssignmentRequest;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class MaintenanceVehicleOperationalHistoryController extends Controller
{
    public function enrollments(Request $request, MaintenanceVehicleProfile $profile, ResolveVehicleOperationalHistory $resolve): JsonResponse
    {
        Gate::authorize('viewOperational', $profile);
        $filters = $this->filters($request);
        $date = $filters['date'] ?? CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $page = $profile->operationalEnrollments()->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(fn ($row) => $this->enrollmentData($row))->values()->all(),
            meta: $this->meta($page, $date, $resolve->enrollment($profile, $date)));
    }

    public function assignments(Request $request, MaintenanceVehicleProfile $profile, ResolveVehicleOperationalHistory $resolve): JsonResponse
    {
        Gate::authorize('viewOperational', $profile);
        $filters = $this->filters($request);
        $date = $filters['date'] ?? CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $page = $profile->picAssignments()->with('pic:id,name,is_active')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(fn ($row) => $this->picData($row))->values()->all(),
            meta: $this->meta($page, $date, $resolve->pic($profile, $date)));
    }

    public function enroll(SaveOperationalEnrollmentRequest $request, MaintenanceVehicleProfile $profile, SaveVehicleOperationalHistory $action): JsonResponse
    {
        try {
            $row = $action->enroll((int) $profile->id, $request->validated(), $request->user());

            return ApiResponse::success($this->enrollmentData($row), 'Histori kewajiban dibuat.', 201);
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function assign(SaveVehiclePicAssignmentRequest $request, MaintenanceVehicleProfile $profile, SaveVehicleOperationalHistory $action): JsonResponse
    {
        try {
            $row = $action->assign((int) $profile->id, $request->validated(), $request->user());

            return ApiResponse::success($this->picData($row), 'Histori penugasan PIC dibuat.', 201);
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'date' => ['sometimes', 'string', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
    }

    private function meta(LengthAwarePaginator $page, string $date, array $effective): array
    {
        return ['date' => $date, 'timezone' => 'Asia/Jakarta', 'effective' => $effective,
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    private function enrollmentData(MaintenanceOperationalEnrollment $row): array
    {
        return ['id' => $row->id, 'vehicle_profile_id' => $row->vehicle_profile_id, 'calendar_id' => $row->calendar_id,
            'eligible' => $row->eligible, 'effective_from' => $row->effective_from->toDateString(),
            'changed_by' => $row->changed_by, 'reason' => $row->reason, 'created_at' => $row->created_at->toIso8601String()];
    }

    private function picData(MaintenanceVehiclePicAssignment $row): array
    {
        return ['id' => $row->id, 'vehicle_profile_id' => $row->vehicle_profile_id, 'user_id' => $row->user_id,
            'pic' => $row->pic?->only(['id', 'name', 'is_active']), 'effective_from' => $row->effective_from->toDateString(),
            'changed_by' => $row->changed_by, 'reason' => $row->reason, 'created_at' => $row->created_at->toIso8601String()];
    }
}
