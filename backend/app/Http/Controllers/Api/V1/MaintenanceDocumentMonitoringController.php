<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceDocumentRequirement;
use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ListDocumentMonitoring;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenanceDocumentMonitoringController extends Controller
{
    public function __invoke(Request $request, ListDocumentMonitoring $query): JsonResponse
    {
        Gate::authorize('viewDocumentMonitoring', MaintenanceVehicleProfile::class);
        $rules = [
            'company_id' => ['sometimes', 'integer', 'min:1'],
            'vehicle_profile_id' => ['sometimes', 'integer', 'min:1'],
            'asset_type' => ['sometimes', Rule::in(['vehicle', 'heavy_equipment'])],
            'asset_active' => ['sometimes', 'boolean'],
            'document_type' => ['sometimes', Rule::in(MaintenanceDocumentRequirement::TYPES)],
            'applicability' => ['sometimes', Rule::in(['required', 'not_required', 'unknown'])],
            'validity_status' => ['sometimes', Rule::in(['valid', 'expiring_soon', 'expires_today', 'expired',
                'not_yet_valid', 'missing', 'unknown', 'not_required'])],
            'check_status' => ['sometimes', Rule::in(['normal', 'due_soon', 'due', 'overdue', 'unknown', 'not_required'])],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
        foreach (array_keys($request->query()) as $field) {
            if (! array_key_exists($field, $rules)) {
                throw ValidationException::withMessages([$field => ['Filter tidak didukung. Laporan hanya untuk kondisi saat ini.']]);
            }
        }
        $filters = Validator::make($request->query(), $rules)->validate();
        $filters['allowed_company_ids'] = app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['company_id']) ? (int) $filters['company_id'] : null);
        $asOf = CarbonImmutable::now('UTC')->startOfSecond();
        $page = $query->paginate($filters, $asOf);

        return ApiResponse::success($page->items(), 'Monitoring dokumen berhasil diambil.', meta: [
            'timezone' => 'Asia/Jakarta', 'as_of_utc' => $asOf->toIso8601String(),
            'scope' => 'global_read_provisional',
            'company_scope_basis' => 'effective_company_scope',
            'evaluation_basis' => 'current_snapshot_not_historical_reconstruction',
            'roster_basis' => 'existing_vehicle_profiles_all_document_types_including_inactive_assets',
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'private, no-store');
    }
}
