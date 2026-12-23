<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Queries\BuildMaintenanceGaAuditReport;
use App\Domain\Maintenance\Queries\BuildMaintenanceGaDashboard;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class MaintenanceGaReportingController extends Controller
{
    private const MAX_EXPORT_ROWS = 5000;

    public function companies(
        Request $request,
        ResolveMaintenanceCompanyScope $scope
    ): Response {
        abort_unless($request->all() === [], 422);

        $actor = User::query()
            ->findOrFail($request->user()->id);

        $canViewAssets = $actor->can('maintenance.assets.view')   && $actor->can('maintenance.assets.view-all-companies');
        $canViewVehicles =  $actor->can('maintenance.vehicles.view')   && $actor->can('maintenance.vehicles.view-all-companies');

        abort_unless(
            $actor->is_active
                && $actor->roles()
                ->where('guard_name', 'web')
                ->exists()
                && (
                    $actor->can('maintenance.ga-dashboard.view')
                    || $canViewAssets || $canViewVehicles
                ),
            403
        );

        $companies = Company::query()
            ->whereIn('id', $scope->companyIds($actor))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name']);

        return ApiResponse::success(
            $companies,
            meta: [
                'maintenance_scope_mode' => $scope->effectiveMode($actor),
            ]
        )->header('Cache-Control', 'private, no-store');
    }

    public function dashboard(
        Request $request,
        BuildMaintenanceGaDashboard $query
    ): Response {
        return $this->dashboardResponse($request, $query, false);
    }

    public function dashboardExport(
        Request $request,
        BuildMaintenanceGaDashboard $query
    ): Response {
        return $this->dashboardResponse($request, $query, true);
    }

    private function dashboardResponse(
        Request $request,
        BuildMaintenanceGaDashboard $query,
        bool $export
    ): Response {
        $result = DB::transaction(function () use (
            $request,
            $query,
            $export
        ): array {
            $filters = $this->filters($request, true);

            [$actor, $allowed] = $this->authorizeCompany(
                $request,
                isset($filters['company_id']) ? (int) $filters['company_id'] : null,
                'maintenance.ga-dashboard.view',
                $export
            );

            $asOf = CarbonImmutable::now('UTC')->startOfSecond();
            $today = $asOf->setTimezone('Asia/Jakarta')->toDateString();

            $kmDate = $filters['km_date'] ?? $today;

            if ($kmDate > $today || substr($kmDate, 0, 4) < '1970') {
                throw ValidationException::withMessages([
                    'km_date' => 'Tanggal KM tidak valid.',
                ]);
            }

            [$from, $to] = $this->period($filters);

            return $query->aggregate(
                isset($filters['company_id']) ? (int) $filters['company_id'] : null,
                $allowed,
                $kmDate,
                $from,
                $to,
                $asOf
            );
        }, attempts: 3);

        if (! $export) {
            return ApiResponse::success($result)
                ->header('Cache-Control', 'private, no-store');
        }

        $rows = [];

        foreach (Arr::dot($result) as $metric => $value) {
            $rows[] = [$metric, $value];
        }

        Log::info('GA dashboard exported.', [
            'actor_id' => $request->user()->id,
            'company_id' => $result['company_id'],
            'company_ids' => $result['company_ids'],
        ]);

        return $this->csv(
            'ga-dashboard.csv',
            ['metric', 'value'],
            $rows
        );
    }

    public function audit(
        Request $request,
        BuildMaintenanceGaAuditReport $query
    ): Response {
        return $this->auditResponse($request, $query, false);
    }

    public function auditExport(
        Request $request,
        BuildMaintenanceGaAuditReport $query
    ): Response {
        return $this->auditResponse($request, $query, true);
    }

    private function auditResponse(
        Request $request,
        BuildMaintenanceGaAuditReport $query,
        bool $export
    ): Response {
        return DB::transaction(function () use (
            $request,
            $query,
            $export
        ): Response {
            $filters = $this->filters($request, false);

            [$actor, $allowed] = $this->authorizeCompany(
                $request,
                (int) $filters['company_id'],
                'maintenance.ga-reports.view',
                $export
            );

            [$from, $to] = $this->period($filters);

            $start = CarbonImmutable::parse($from, 'Asia/Jakarta')
                ->startOfDay()->utc()->toDateTimeString();

            $end = CarbonImmutable::parse($to, 'Asia/Jakarta')
                ->addDay()->startOfDay()->utc()->toDateTimeString();

            $report = $query->query(
                (int) $filters['company_id'],
                $allowed,
                $start,
                $end,
                $filters['module'] ?? null
            );

            if (! $export) {
                $page = $report->paginate(
                    (int) ($filters['per_page'] ?? 25),
                    ['*'],
                    'page',
                    (int) ($filters['page'] ?? 1)
                );

                return ApiResponse::success(
                    $page->items(),
                    meta: [
                        'company_id' => (int) $filters['company_id'],
                        'pagination' => [
                            'current_page' => $page->currentPage(),
                            'last_page' => $page->lastPage(),
                            'total' => $page->total(),
                        ],
                    ]
                )->header('Cache-Control', 'private, no-store');
            }

            $rows = $report->limit(self::MAX_EXPORT_ROWS + 1)->get();

            abort_if(
                $rows->count() > self::MAX_EXPORT_ROWS,
                422,
                'Maksimal 5000 baris per ekspor. Persempit periode atau modul.'
            );

            Log::info('GA audit report exported.', [
                'actor_id' => $actor->id,
                'company_id' => (int) $filters['company_id'],
                'module' => $filters['module'] ?? 'all',
                'from' => $from,
                'to' => $to,
                'row_count' => $rows->count(),
            ]);

            $headers = [
                'module',
                'event_id',
                'subject_id',
                'event_type',
                'actor_id',
                'before_value',
                'after_value',
                'from_company_id',
                'to_company_id',
                'occurred_at_utc',
            ];

            return $this->csv(
                'ga-audit-report.csv',
                $headers,
                $rows->map(static fn($row) => array_map(static fn($column) => $row->{$column}, $headers))->all()
            );
        }, attempts: 3);
    }

    private function authorizeCompany(
        Request $request,
        ?int $companyId,
        string $permission,
        bool $export
    ): array {
        if ($companyId !== null) {
            Company::query()->sharedLock()->findOrFail($companyId);
        }

        $actor = User::query()
            ->sharedLock()
            ->findOrFail($request->user()->id);

        $scope = app(ResolveMaintenanceCompanyScope::class);

        abort_unless(
            $actor->is_active
                && $actor->roles()->where('guard_name', 'web')->exists()
                && $actor->can($permission)
                && ($companyId === null ? $scope->companyIds($actor) !== [] : $scope->allows($actor, $companyId)),
            403
        );

        if ($export) {
            abort_unless(
                $actor->can('maintenance.ga-reports.export'),
                403
            );
        }

        $allowed = $scope->companyIds($actor);

        return [$actor, $allowed];
    }

    private function filters(Request $request, bool $dashboard): array
    {
        abort_unless($request->all() === $request->query(), 422);

        return OperationalCalendarInput::validate($request->query(), [
            'company_id' => [$dashboard ? 'sometimes' : 'required', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
            ...($dashboard ? [
                'km_date' => ['sometimes', 'date_format:Y-m-d'],
            ] : [
                'module' => [
                    'sometimes',
                    Rule::in(BuildMaintenanceGaAuditReport::MODULES),
                ],
                'per_page' => ['sometimes', 'integer', 'between:1,100'],
                'page' => ['sometimes', 'integer', 'between:1,100000'],
            ]),
        ]);
    }

    private function period(array $filters): array
    {
        $now = CarbonImmutable::now('Asia/Jakarta');

        $from = CarbonImmutable::parse(
            $filters['date_from'] ?? $now->startOfMonth()->toDateString(),
            'Asia/Jakarta'
        )->startOfDay();

        $to = CarbonImmutable::parse(
            $filters['date_to'] ?? $now->endOfMonth()->toDateString(),
            'Asia/Jakarta'
        )->startOfDay();

        if (
            $from->year < 1970
            || $to->year > 9998
            || $to->lessThan($from)
            || $to->greaterThan($from->addDays(365))
        ) {
            throw ValidationException::withMessages([
                'date_to' => 'Periode harus valid dan maksimal 366 hari.',
            ]);
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    private function csv(
        string $filename,
        array $headers,
        array $rows
    ): Response {
        $stream = fopen('php://temp', 'w+');

        fwrite($stream, "\xEF\xBB\xBF");

        fputcsv($stream, $headers, ',', '"', '');

        foreach ($rows as $row) {
            $safe = array_map(static function ($value): string {
                if ($value === null) {
                    return '';
                }

                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }

                $value = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : (string) $value;

                // Cegah CSV formula injection di aplikasi spreadsheet.
                if (preg_match('/^[\s]*[=+\-@]|\A[\t\r\n]/u', $value)) {
                    return "'" . $value;
                }

                return $value;
            }, $row);

            fputcsv($stream, $safe, ',', '"', '');
        }

        rewind($stream);

        $content = stream_get_contents($stream);

        fclose($stream);

        return new Response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
