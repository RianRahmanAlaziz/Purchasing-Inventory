<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Actions\PublishOperationalCalendar;
use App\Domain\Maintenance\Exceptions\OperationalCalendarConflict;
use App\Domain\Maintenance\Models\MaintenanceOperationalCalendar;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Maintenance\SaveOperationalCalendarRequest;
use App\Http\Resources\Api\V1\MaintenanceOperationalCalendarVersionResource;
use App\Support\ApiResponse;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class MaintenanceOperationalCalendarController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', MaintenanceOperationalCalendar::class);
        $filters = $request->validate([
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = MaintenanceOperationalCalendar::query()->with('company:id,name')->withCount('versions');
        $allowed = app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['company_id']) ? (int) $filters['company_id'] : null);
        $query->whereIn('company_id', $allowed);
        if (isset($filters['company_id'])) {
            $query->where('company_id', $filters['company_id']);
        }
        $page = $query->orderBy('company_id')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(static fn ($calendar): array => [
            'id' => $calendar->id,
            'company_id' => $calendar->company_id,
            'company_name' => $calendar->company?->name,
            'versions_count' => $calendar->versions_count,
            'created_by' => $calendar->created_by,
            'created_at' => $calendar->created_at->toIso8601String(),
        ])->values()->all(), meta: $this->meta($page));
    }

    public function versions(Request $request, MaintenanceOperationalCalendar $calendar): JsonResponse
    {
        Gate::authorize('view', $calendar);
        $filters = $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = $calendar->versions()->with('event')->orderByDesc('effective_from')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(
            static fn ($version): array => (new MaintenanceOperationalCalendarVersionResource($version))->toArray($request)
        )->values()->all(), meta: $this->meta($page));
    }

    public function store(SaveOperationalCalendarRequest $request, PublishOperationalCalendar $action): JsonResponse
    {
        try {
            $version = $action->create($request->validated(), $request->user());

            return ApiResponse::success((new MaintenanceOperationalCalendarVersionResource($version))->toArray($request), 'Kalender PT dibuat.', 201);
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    public function publish(SaveOperationalCalendarRequest $request, MaintenanceOperationalCalendar $calendar, PublishOperationalCalendar $action): JsonResponse
    {
        try {
            $version = $action->publish((int) $calendar->id, $request->validated(), $request->user());

            return ApiResponse::success((new MaintenanceOperationalCalendarVersionResource($version))->toArray($request), 'Versi kalender dipublikasikan.', 201);
        } catch (OperationalCalendarConflict $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        }
    }

    private function meta(LengthAwarePaginator $page): array
    {
        return ['pagination' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }
}
