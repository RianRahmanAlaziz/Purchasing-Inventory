<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\PublishNationalHolidaySet;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceNationalHolidaySet;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\PublishNationalHolidaySetRequest;
use App\Http\Resources\Api\V1\MaintenanceNationalHolidaySetResource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class MaintenanceNationalHolidayController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', MaintenanceNationalHolidaySet::class);
        $filters = $request->validate([
            'year' => ['sometimes', 'integer', 'between:1000,9999'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = MaintenanceNationalHolidaySet::query()->withCount('holidays');
        if (isset($filters['year'])) {
            $query->where('year', $filters['year']);
        }
        $page = $query->orderByDesc('year')->orderByDesc('effective_from')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(
            static fn ($set): array => (new MaintenanceNationalHolidaySetResource($set))->toArray($request)
        )->values()->all(), meta: ['pagination' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function show(Request $request, MaintenanceNationalHolidaySet $holidaySet): JsonResponse
    {
        Gate::authorize('view', $holidaySet);

        return ApiResponse::success((new MaintenanceNationalHolidaySetResource($holidaySet->load('holidays')))->toArray($request));
    }

    public function store(PublishNationalHolidaySetRequest $request, PublishNationalHolidaySet $action): JsonResponse
    {
        try {
            $set = $action->execute($request->validated(), $request->user());

            return ApiResponse::success((new MaintenanceNationalHolidaySetResource($set))->toArray($request), 'Dataset libur nasional dipublikasikan.', 201);
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }
}
