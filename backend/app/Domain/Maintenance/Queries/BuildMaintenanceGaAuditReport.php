<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class BuildMaintenanceGaAuditReport
{
    public const MODULES = [
        'request',
        'work_order',
        'vehicle_loan',
        'asset_movement',
        'disposal',
        'atk',
        'facility',
        'lease',
        'document',
    ];

    public function query(
        int $companyId,
        array $allowedCompanies,
        string $fromUtc,
        string $toUtc,
        ?string $module = null
    ): Builder {
        $queries = [];

        // Maintenance Request: hanya event dalam scope yang dapat ditentukan.
        $requests = DB::table('maintenance_request_transitions as e')
            ->join('maintenance_requests as p', 'p.id', '=', 'e.request_id')
            ->where(function ($query) use ($companyId): void {
                $query->whereExists(function ($review) use ($companyId): void {
                    $review->selectRaw('1')
                        ->from('maintenance_request_transitions as r')
                        ->whereColumn('r.request_id', 'p.id')
                        ->where('r.to_status', 'reviewed')
                        ->where('r.reviewed_company_id', $companyId)
                        ->whereColumn('e.sequence_no', '>=', 'r.sequence_no');
                })->orWhere(function ($unreviewed) use ($companyId): void {
                    $unreviewed->where('p.reported_company_id', $companyId)
                        ->whereNotExists(function ($review): void {
                            $review->selectRaw('1')
                                ->from('maintenance_request_transitions as r')
                                ->whereColumn('r.request_id', 'p.id')
                                ->where('r.to_status', 'reviewed');
                        });
                });
            })
            ->whereNotExists(function ($query) use ($companyId): void {
                $query->selectRaw('1')
                    ->from('maintenance_request_transitions as r')
                    ->whereColumn('r.request_id', 'p.id')
                    ->where('r.to_status', 'reviewed')
                    ->where(function ($scope) use ($companyId): void {
                        $scope->whereNull('r.reviewed_company_id')
                            ->orWhere('r.reviewed_company_id', '<>', $companyId);
                    });
            });
        if ($module === null || $module === 'request') {
            $candidates = (clone $requests)
                ->where('e.created_at', '>=', $fromUtc)
                ->where('e.created_at', '<', $toUtc)
                ->select('p.id')
                ->distinct();

            $resolver = app(ResolveMaintenanceRequestState::class);
            $asOf = CarbonImmutable::now('UTC')->startOfSecond();

            $excluded = [];

            foreach (
                MaintenanceRequest::query()
                    ->whereIn('id', $candidates)
                    ->lazyById(100) as $request
            ) {
                $state = $resolver->resolve($request, $asOf);

                $effectiveCompany = $state['reviewed_company_id']
                    ?? $request->reported_company_id;

                if (
                    $state['status'] === 'unknown'
                    || (int) $effectiveCompany !== $companyId
                ) {
                    $excluded[] = (int) $request->id;
                }
            }

            if ($excluded !== []) {
                $requests->whereIntegerNotInRaw('p.id', $excluded);
            }
        }

        $queries['request'] = $this->project(
            $requests,
            'request',
            'e.request_id',
            "'transition'",
            'e.actor_id',
            'e.from_status',
            'e.to_status'
        );

        // Work Order.
        $queries['work_order'] = $this->project(
            DB::table('maintenance_work_order_events as e')
                ->join('maintenance_work_orders as p', 'p.id', '=', 'e.work_order_id')
                ->where('p.company_id', $companyId),
            'work_order',
            'e.work_order_id',
            'e.event_type',
            'e.actor_id',
            'e.from_status',
            'e.to_status'
        );

        // Vehicle Loan.
        $queries['vehicle_loan'] = $this->project(
            DB::table('maintenance_vehicle_loan_events as e')
                ->join('maintenance_vehicle_loans as p', 'p.id', '=', 'e.vehicle_loan_id')
                ->where('p.company_id', $companyId),
            'vehicle_loan',
            'e.vehicle_loan_id',
            'e.event_type',
            'e.actor_id',
            'e.from_status',
            'e.to_status'
        );

        // Mutasi aset: kedua PT harus berada dalam scope actor.
        $assetEvents = DB::table('asset_events as e')
            ->where(function ($query) use ($companyId): void {
                $query->where('e.from_company_id', $companyId)
                    ->orWhere('e.to_company_id', $companyId);
            })
            ->where(function ($query) use ($allowedCompanies): void {
                $query->whereNull('e.from_company_id')
                    ->orWhereIn('e.from_company_id', $allowedCompanies);
            })
            ->where(function ($query) use ($allowedCompanies): void {
                $query->whereNull('e.to_company_id')
                    ->orWhereIn('e.to_company_id', $allowedCompanies);
            });

        $queries['asset_movement'] = $this->project(
            $assetEvents,
            'asset_movement',
            'e.office_asset_id',
            'e.action',
            'e.actor_id',
            'e.from_status',
            'e.to_status',
            'e.from_company_id',
            'e.to_company_id'
        );

        // Disposal.
        $queries['disposal'] = $this->project(
            DB::table('maintenance_asset_disposal_events as e')
                ->join('maintenance_asset_disposals as p', 'p.id', '=', 'e.disposal_id')
                ->where('p.company_id', $companyId)
                ->whereIn('p.location_company_id', $allowedCompanies),
            'disposal',
            'e.disposal_id',
            'e.event_type',
            'e.actor_id',
            'e.from_status',
            'e.to_status'
        );

        // Mutasi stok ATK, termasuk saldo sebelum dan sesudah.
        $queries['atk'] = $this->project(
            DB::table('stock_movements as e')
                ->where('e.company_id', $companyId)
                ->whereIn('e.item_id', Item::query()->atk()->select('items.id')),
            'atk',
            'e.item_id',
            'e.movement_type',
            'e.created_by',
            'e.balance_before',
            'e.balance_after'
        );

        // Inspeksi fasilitas.
        $queries['facility'] = $this->project(
            DB::table('maintenance_facility_check_events as e')
                ->join('maintenance_facility_checks as p', 'p.id', '=', 'e.check_id')
                ->where('p.company_id', $companyId),
            'facility',
            'e.check_id',
            'e.event_type',
            'e.actor_id',
            "'scheduled'",
            "CASE WHEN e.event_type = 'complete' THEN 'completed'
                WHEN e.event_type = 'cancel' THEN 'cancelled'
                ELSE NULL END"
        );

        // Monitoring kontrak sewa.
        $queries['lease'] = $this->project(
            DB::table('maintenance_lease_monitor_events as e')
                ->join('maintenance_lease_terms as t', 't.id', '=', 'e.term_id')
                ->join('maintenance_leases as p', 'p.id', '=', 't.lease_id')
                ->where('p.company_id', $companyId),
            'lease',
            'e.term_id',
            'e.event_type',
            'e.actor_id',
            'NULL',
            'NULL'
        );

        // Pengajuan versi dokumen berdasarkan snapshot PT pemilik.
        $queries['document'] = $this->project(
            DB::table('maintenance_document_versions as e')
                ->where('e.owner_company_id', $companyId),
            'document',
            'e.requirement_id',
            "'submitted'",
            'e.submitted_by',
            'NULL',
            'e.expires_on'
        );

        if ($module !== null) {
            abort_unless(isset($queries[$module]), 422);

            $queries = [$module => $queries[$module]];
        }

        $union = null;

        foreach ($queries as $query) {
            $query->where('e.created_at', '>=', $fromUtc)
                ->where('e.created_at', '<', $toUtc);

            if ($union === null) {
                $union = $query;
            } else {
                $union->unionAll($query);
            }
        }

        return DB::query()
            ->fromSub($union, 'audit')
            ->orderByDesc('occurred_at_utc')
            ->orderBy('module')
            ->orderByDesc('event_id');
    }

    private function project(
        Builder $query,
        string $module,
        string $subject,
        string $event,
        string $actor,
        string $before,
        string $after,
        string $fromCompany = 'NULL',
        string $toCompany = 'NULL'
    ): Builder {
        // SQL expressions berasal dari daftar internal, bukan input client.
        return $query->selectRaw("
            ? AS module,
            e.id AS event_id,
            {$subject} AS subject_id,
            {$event} AS event_type,
            {$actor} AS actor_id,
            {$before} AS before_value,
            {$after} AS after_value,
            {$fromCompany} AS from_company_id,
            {$toCompany} AS to_company_id,
            e.created_at AS occurred_at_utc
        ", [$module]);
    }
}
