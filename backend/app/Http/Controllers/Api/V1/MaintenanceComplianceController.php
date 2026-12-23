<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ListVehicleCompliance;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenanceComplianceController extends Controller
{
    public function __invoke(Request $request, ListVehicleCompliance $query): JsonResponse
    {
        Gate::authorize('viewCompliance', MaintenanceVehicleProfile::class);

        $filters = $request->validate([
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'timezone' => ['sometimes', Rule::in(['Asia/Jakarta'])],
            'company_id' => ['sometimes', 'integer', Rule::exists('companies', 'id')],
            'obligation_status' => ['sometimes', Rule::in(['unknown', 'not_required', 'pending', 'on_time', 'overdue', 'late', 'exempt'])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]);

        $asOf = CarbonImmutable::now('UTC')->startOfSecond();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['date'], 'Asia/Jakarta');
        if (! $start || $start->toDateString() !== $filters['date']
            || $start->utc()->year < 1000 || $start->greaterThan($asOf)) {
            throw ValidationException::withMessages(['date' => ['Tanggal laporan harus valid dan tidak boleh di masa depan (WIB).']]);
        }

        $page = $query->paginate(
            $filters['date'], $asOf, isset($filters['company_id']) ? (int) $filters['company_id'] : null,
            $filters['obligation_status'] ?? null, (int) ($filters['per_page'] ?? 15), (int) ($filters['page'] ?? 1),
            allowedCompanyIds: app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['company_id']) ? (int) $filters['company_id'] : null),
        );

        return ApiResponse::success(
            data: $page->items(),
            message: 'Laporan kepatuhan pencatatan KM berhasil diambil.',
            meta: [
                'date' => $filters['date'],
                'timezone' => 'Asia/Jakarta',
                'as_of_utc' => $asOf->toIso8601String(),
                'window_start_utc' => $start->utc()->toIso8601String(),
                'window_end_exclusive_utc' => $start->addDay()->utc()->toIso8601String(),
                'cutoff_at' => $start->setTime(16, 0, 0)->utc()->toIso8601String(),
                'roster_basis' => 'historical_enrollment_with_unverified_legacy_candidates',
                'evidence_basis' => 'measurement_and_original_entry_time',
                'scope' => 'global_read_provisional',
                'company_scope_basis' => 'effective_company_scope',
                'pagination' => [
                    'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(), 'total' => $page->total(),
                ],
            ],
        );
    }
}
