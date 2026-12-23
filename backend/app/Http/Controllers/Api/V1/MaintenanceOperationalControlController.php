<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Maintenance\Models\MaintenanceVehicleProfile;
use App\Domain\Maintenance\Queries\ListOperationalControl;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MaintenanceOperationalControlController extends Controller
{
    public function __invoke(Request $request, ListOperationalControl $query): JsonResponse
    {
        Gate::authorize('viewMeterCoverage', MaintenanceVehicleProfile::class);

        // No hidden timezone, calendar, or daily cutoff policy.
        $filters = $request->validate([
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'timezone' => ['required', 'string', 'timezone'],
            'company_id' => ['sometimes', 'integer', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'coverage_status' => ['sometimes', Rule::in(['recorded', 'not_recorded'])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $asOf = CarbonImmutable::now('UTC')->startOfSecond();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['date'], $filters['timezone']);
        $end = $start->addDay()->startOfDay();

        if ($start->format('Y-m-d') !== $filters['date']
            || $start->utc()->year < 1000 || $end->utc()->year > 9999
            || $start->utc()->greaterThan($asOf)) {
            throw ValidationException::withMessages([
                'date' => ['Tanggal laporan harus valid dan tidak boleh berada di masa depan pada zona waktu pilihan.'],
            ]);
        }

        $page = $query->paginate(
            $start,
            $end,
            $asOf,
            isset($filters['company_id']) ? (int) $filters['company_id'] : null,
            $filters['coverage_status'] ?? null,
            (int) ($filters['per_page'] ?? 15),
            app(ResolveMaintenanceCompanyScope::class)->requireIds($request->user(), isset($filters['company_id']) ? (int) $filters['company_id'] : null)
        );

        return ApiResponse::success(
            data: $page->getCollection()->values()->all(),
            message: 'Preview cakupan pencatatan KM berhasil diambil.',
            meta: [
                'date' => $filters['date'],
                'timezone' => $filters['timezone'],
                'window_start_utc' => $start->utc()->toIso8601String(),
                'window_end_exclusive_utc' => $end->utc()->toIso8601String(),
                'as_of_utc' => $asOf->toIso8601String(),
                'roster_basis' => 'current_active_odometer_vehicles',
                'evidence_basis' => 'measurement_time',
                'overdue_policy' => 'not_approved',
                'pagination' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
            ]
        );
    }
}
