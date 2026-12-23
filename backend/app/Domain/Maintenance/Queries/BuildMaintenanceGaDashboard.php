<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Company\Models\Company;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceAssetDisposal;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class BuildMaintenanceGaDashboard
{
    /** Compose existing evaluators by their authoritative PT, never average percentages. */
    public function aggregate(?int $companyId, array $allowedCompanies, string $kmDate, string $from, string $to, CarbonImmutable $asOf): array
    {
        $ids = $companyId === null ? $allowedCompanies : [$companyId];
        $reports = array_map(fn (int $id): array => $this->execute($id, $allowedCompanies, $kmDate, $from, $to, $asOf), $ids);
        $result = array_shift($reports);
        foreach ($reports as $report) {
            foreach (['km_compliance.statuses', 'service.plan_statuses', 'documents.validity_statuses', 'documents.check_statuses', 'requests.statuses', 'work_orders.statuses', 'assets.active_by_type', 'vehicle_loans.statuses', 'disposals.statuses'] as $path) {
                $counts = data_get($result, $path);
                foreach (data_get($report, $path) as $status => $count) {
                    $counts[$status] = ($counts[$status] ?? 0) + $count;
                }
                data_set($result, $path, $counts);
            }
            foreach (['km_compliance.evaluated_obligations', 'service.assets_due_or_overdue', 'work_orders.open', 'assets.total', 'assets.active', 'facility.scheduled', 'facility.completed', 'facility.cancelled', 'facility.overdue', 'leases.terms_in_period', 'leases.due_today', 'leases.date_passed', 'leases.checked_in_period'] as $path) {
                data_set($result, $path, data_get($result, $path) + data_get($report, $path));
            }
        }
        $denominator = $result['km_compliance']['evaluated_obligations'];
        $result['km_compliance']['on_time_percent'] = $denominator === 0 ? null : round(($result['km_compliance']['statuses']['on_time'] ?? 0) / $denominator * 100, 2);
        // One SKU can have balances at several PTs; count distinct SKUs, not balances or quantities.
        $atk = Item::query()->atk()->inInventory()->where('items.is_active', true)
            ->whereHas('category', fn ($query) => $query->where('is_active', true))
            ->whereHas('balances', fn ($query) => $query->whereIn('company_id', $ids));
        $low = (clone $atk)->where(function ($query) use ($ids): void {
            foreach ($ids as $id) {
                $query->orWhere(function ($pt) use ($id): void {
                    $pt->whereHas('balances', fn ($balance) => $balance->where('company_id', $id))
                        ->whereRaw(Item::stockExpression($id).' <= items.minimum_stock');
                });
            }
        });
        $result['atk'] = ['total_skus' => $atk->count(), 'low_stock_skus' => $low->count()];
        $result['company_id'] = $companyId;
        $result['company_ids'] = $ids;
        $result['companies'] = Company::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'name'])->toArray();
        $result['basis']['atk'] = 'distinct_skus_low_in_any_selected_company';

        return $result;
    }

    public function execute(
        int $companyId,
        array $allowedCompanies,
        string $kmDate,
        string $from,
        string $to,
        CarbonImmutable $asOf
    ): array {
        $today = $asOf->setTimezone('Asia/Jakarta')->toDateString();

        // Kepatuhan KM menggunakan evaluator existing.
        $km = [];

        app(ListVehicleCompliance::class)->paginate(
            $kmDate,
            $asOf,
            $companyId,
            null,
            1,
            1,
            function (array $row) use (&$km): void {
                $this->increment($km, $row['obligation_status']);
            }
        );

        $onTime = $km['on_time'] ?? 0;

        $evaluated = $onTime
            + ($km['late'] ?? 0)
            + ($km['overdue'] ?? 0);

        // Jadwal servis.
        $services = [];
        $dueAssets = [];

        app(ListServiceSchedules::class)->paginate([
            'company_id' => $companyId,
            'page' => 1,
            'per_page' => 1,
        ], $asOf, function (array $row) use (&$services, &$dueAssets): void {
            if (! $row['asset_active']) {
                return;
            }

            $this->increment($services, $row['status']);

            if (in_array($row['status'], ['due', 'overdue'], true)) {
                $dueAssets[$row['asset_id']] = true;
            }
        });

        // Monitoring dokumen.
        $documentValidity = [];
        $documentChecks = [];

        app(ListDocumentMonitoring::class)->paginate([
            'company_id' => $companyId,
            'asset_active' => true,
            'page' => 1,
            'per_page' => 1,
        ], $asOf, function (array $row) use (
            &$documentValidity,
            &$documentChecks
        ): void {
            $this->increment($documentValidity, $row['validity']['status']);
            $this->increment($documentChecks, $row['check']['status']);
        });

        // Maintenance Request berdasarkan PT hasil review.
        $requests = [];

        $requestResolver = app(ResolveMaintenanceRequestState::class);

        $requestQuery = MaintenanceRequest::query()
            ->where(function ($query) use ($companyId): void {
                $query->where('reported_company_id', $companyId)
                    ->orWhereHas('transitions', fn ($transition) => $transition->where('reviewed_company_id', $companyId));
            });

        foreach ($requestQuery->lazyById(100) as $request) {
            $state = $requestResolver->resolve($request, $asOf);

            // Histori invalid tidak digunakan untuk menentukan scope.
            if ($state['status'] === 'unknown') {
                continue;
            }

            $effectiveCompany = $state['reviewed_company_id']
                ?? $request->reported_company_id;

            if ((int) $effectiveCompany !== $companyId) {
                continue;
            }

            $this->increment($requests, $state['status']);
        }

        // Work Order: status dari event ledger existing.
        $workOrders = [];

        $woResolver = app(ResolveMaintenanceWorkOrderState::class);

        foreach (
            MaintenanceWorkOrder::query()
                ->where('company_id', $companyId)
                ->lazyById(100) as $wo
        ) {
            $state = $woResolver->resolve($wo, $asOf);

            $this->increment($workOrders, $state['status']);
        }

        $openWorkOrders = array_sum(array_intersect_key(
            $workOrders,
            array_flip(['draft', 'assigned', 'in_progress', 'completed'])
        ));

        // Register aset.
        $assets = MaintenanceAsset::query()
            ->where('company_id', $companyId);

        $assetTypes = (clone $assets)
            ->where('is_active', true)
            ->selectRaw('asset_type, COUNT(*) AS total')
            ->groupBy('asset_type')
            ->pluck('total', 'asset_type')
            ->map(fn ($value) => (int) $value)
            ->all();

        // Peminjaman kendaraan.
        $loans = [];

        $loanResolver = app(ResolveMaintenanceVehicleLoanState::class);

        foreach (
            MaintenanceVehicleLoan::query()
                ->where('company_id', $companyId)
                ->lazyById(100) as $loan
        ) {
            $state = $loanResolver->resolve($loan, $asOf);

            $this->increment($loans, $state['status']);
        }

        // Disposal: scope pemilik dan lokasi fisik wajib terpenuhi.
        $disposals = [];

        $disposalResolver = app(ResolveMaintenanceAssetDisposalState::class);

        foreach (
            MaintenanceAssetDisposal::query()
                ->where('company_id', $companyId)
                ->whereIn('location_company_id', $allowedCompanies)
                ->lazyById(100) as $disposal
        ) {
            $state = $disposalResolver->resolve($disposal);

            $this->increment($disposals, $state['status']);
        }

        // Low-stock ATK mengikuti ketentuan procurement existing.
        $atk = Item::query()->atk()->inInventory()
            ->where('items.is_active', true)
            ->whereHas('category', fn ($query) => $query->where('is_active', true))
            ->whereHas('balances', fn ($query) => $query->where('company_id', $companyId));

        $lowStock = (clone $atk)
            ->whereRaw(Item::stockExpression($companyId).' <= items.minimum_stock')
            ->count();

        // Inspeksi fasilitas dalam periode.
        $facility = DB::table('maintenance_facility_checks')
            ->where('company_id', $companyId)
            ->whereBetween('scheduled_on', [$from, $to]);

        $facilitySummary = [
            'scheduled' => (clone $facility)->where('status', 'scheduled')->count(),
            'completed' => (clone $facility)->where('status', 'completed')->count(),
            'cancelled' => (clone $facility)->where('status', 'cancelled')->count(),
            'overdue' => (clone $facility)
                ->where('status', 'scheduled')
                ->where('scheduled_on', '<', $today)->count(),
        ];

        // Termin sewa: tanggal terlewati tidak sama dengan belum dibayar.
        $leaseTerms = DB::table('maintenance_lease_terms as t')
            ->join('maintenance_leases as l', 'l.id', '=', 't.lease_id')
            ->where('l.company_id', $companyId)
            ->whereBetween('t.due_date', [$from, $to]);

        $fromUtc = CarbonImmutable::parse($from, 'Asia/Jakarta')
            ->startOfDay()->utc();

        $toUtc = CarbonImmutable::parse($to, 'Asia/Jakarta')
            ->addDay()->startOfDay()->utc();

        $checked = (clone $leaseTerms)
            ->whereExists(function ($query) use ($fromUtc, $toUtc): void {
                $query->selectRaw('1')
                    ->from('maintenance_lease_monitor_events as e')
                    ->whereColumn('e.term_id', 't.id')
                    ->where('e.event_type', 'checked')
                    ->where('e.created_at', '>=', $fromUtc)
                    ->where('e.created_at', '<', $toUtc);
            })->count();

        return [
            'company_id' => $companyId,
            'timezone' => 'Asia/Jakarta',
            'as_of_utc' => $asOf->toIso8601String(),
            'period' => [
                'from' => $from,
                'to' => $to,
            ],
            'km_compliance' => [
                'date' => $kmDate,
                'statuses' => $km,
                'evaluated_obligations' => $evaluated,
                'on_time_percent' => $evaluated === 0
                    ? null
                    : round(($onTime / $evaluated) * 100, 2),
            ],
            'service' => [
                'plan_statuses' => $services,
                'assets_due_or_overdue' => count($dueAssets),
            ],
            'documents' => [
                'validity_statuses' => $documentValidity,
                'check_statuses' => $documentChecks,
            ],
            'requests' => [
                'statuses' => $requests,
            ],
            'work_orders' => [
                'statuses' => $workOrders,
                'open' => $openWorkOrders,
            ],
            'assets' => [
                'total' => (clone $assets)->count(),
                'active' => (clone $assets)->where('is_active', true)->count(),
                'active_by_type' => $assetTypes,
            ],
            'vehicle_loans' => [
                'statuses' => $loans,
            ],
            'disposals' => [
                'statuses' => $disposals,
            ],
            'atk' => [
                'total_skus' => (clone $atk)->count(),
                'low_stock_skus' => $lowStock,
            ],
            'facility' => $facilitySummary,
            'leases' => [
                'terms_in_period' => (clone $leaseTerms)->count(),
                'due_today' => (clone $leaseTerms)
                    ->where('t.due_date', $today)->count(),
                'date_passed' => (clone $leaseTerms)
                    ->where('t.due_date', '<', $today)->count(),
                'checked_in_period' => $checked,
            ],
            'basis' => [
                'km' => 'selected_obligation_date',
                'other_statuses' => 'current_snapshot',
                'facility' => 'scheduled_date_in_period',
                'leases' => 'due_date_in_period_not_payment_status',
                'requests' => 'verified_company_scope_only',
            ],
        ];
    }

    private function increment(array &$counts, string $status): void
    {
        $counts[$status] = ($counts[$status] ?? 0) + 1;
    }
}
