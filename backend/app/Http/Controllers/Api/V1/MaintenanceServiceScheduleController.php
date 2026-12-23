<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ListServiceSchedules;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenanceServiceScheduleController extends Controller
{
    public function __invoke(Request $request, ListServiceSchedules $query): JsonResponse
    {
        Gate::authorize('viewServiceSchedules', MaintenanceVehicleProfile::class);
        $rules = [
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            'plan_id' => ['sometimes', 'integer', 'min:1'],
            'asset_type' => ['sometimes', Rule::in(['vehicle', 'heavy_equipment'])],
            'status' => ['sometimes', Rule::in(['normal', 'due_soon', 'due', 'overdue', 'unknown'])],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
        foreach (array_keys($request->query()) as $field) {
            if (! array_key_exists($field, $rules)) {
                throw ValidationException::withMessages([$field => ['Filter tidak didukung. Laporan hanya untuk kondisi saat ini.']]);
            }
        }
        $filters = $request->validate($rules);
        $filters['allowed_company_ids'] = app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['company_id']) ? (int) $filters['company_id'] : null);
        $asOf = CarbonImmutable::now('UTC')->startOfSecond();
        $page = $query->paginate($filters, $asOf);

        return ApiResponse::success($page->items(), 'Jadwal servis berhasil diambil.', meta: [
            'timezone' => 'Asia/Jakarta',
            'as_of_utc' => $asOf->toIso8601String(),
            'evaluation_basis' => 'current_snapshot_not_historical_reconstruction',
            'scope' => 'global_read_provisional',
            'company_scope_basis' => 'effective_company_scope',
            'roster_basis' => 'existing_plans_including_inactive_assets',
            'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ]);
    }
}
