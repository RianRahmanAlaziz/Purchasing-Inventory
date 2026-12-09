<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\SaveMaintenanceMeterReading;
use App\Domain\Maintenance\Exceptions\MeterReadingConflict;
use App\Domain\Maintenance\Models\MaintenanceMeterReading;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\SaveMaintenanceMeterReadingRequest;
use App\Http\Resources\Api\V1\MaintenanceMeterReadingResource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class MaintenanceMeterReadingController extends Controller
{
    public function index(Request $request, MaintenanceVehicleProfile $profile): JsonResponse
    {
        Gate::authorize('viewMeters', $profile);
        $filters = $request->validate([
            'meter_type' => ['sometimes', Rule::in(MaintenanceMeterReading::METER_TYPES)],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = $profile->meterReadings();
        if (isset($filters['meter_type'])) {
            $query->where('meter_type', $filters['meter_type']);
        }
        $page = $query->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success(
            $page->getCollection()->map(static fn ($reading): array => (new MaintenanceMeterReadingResource($reading))->toArray($request))->values()->all(),
            'Riwayat meter berhasil diambil.',
            meta: ['pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ]]
        );
    }

    public function latest(Request $request, MaintenanceVehicleProfile $profile): JsonResponse
    {
        Gate::authorize('viewMeters', $profile);
        $data = [];
        foreach (MaintenanceMeterReading::METER_TYPES as $type) {
            $reading = $profile->meterReadings()->where('meter_type', $type)->first();
            $data[$type] = $reading === null ? null : (new MaintenanceMeterReadingResource($reading))->toArray($request);
        }

        return ApiResponse::success($data, 'Pembacaan terakhir berhasil diambil.');
    }

    public function show(Request $request, MaintenanceVehicleProfile $profile, MaintenanceMeterReading $reading): JsonResponse
    {
        Gate::authorize('viewMeters', $profile);
        abort_unless((int) $reading->vehicle_profile_id === (int) $profile->id, 404);

        return ApiResponse::success(
            (new MaintenanceMeterReadingResource($reading->load('events')))->toArray($request),
            'Detail dan audit meter berhasil diambil.'
        );
    }

    public function store(SaveMaintenanceMeterReadingRequest $request, MaintenanceVehicleProfile $profile, SaveMaintenanceMeterReading $action): JsonResponse
    {
        try {
            $reading = $action->record((int) $profile->id, $request->validated(), $request->user());

            return ApiResponse::success((new MaintenanceMeterReadingResource($reading))->toArray($request), 'Pembacaan meter tersimpan.', 201);
        } catch (MeterReadingConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function correct(SaveMaintenanceMeterReadingRequest $request, MaintenanceVehicleProfile $profile, MaintenanceMeterReading $reading, SaveMaintenanceMeterReading $action): JsonResponse
    {
        try {
            $updated = $action->correct((int) $profile->id, (int) $reading->id, $request->validated(), $request->user());

            return ApiResponse::success((new MaintenanceMeterReadingResource($updated))->toArray($request), 'Koreksi meter tersimpan.');
        } catch (MeterReadingConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }
}
