<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Maintenance\Exceptions\MaintenanceDocumentFileException;
use App\Domain\Maintenance\Models\MaintenanceAssetDisposal;
use App\Domain\Maintenance\Models\MaintenanceDocumentFile;
use App\Domain\Maintenance\Models\MaintenanceLeaseFile;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceVehicleLoan;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvidence;
use App\Domain\Maintenance\Queries\ResolveMaintenanceAssetDisposalState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceVehicleLoanState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Domain\Maintenance\Support\MaintenanceDocumentFileStorage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AuditMaintenance extends Command
{
    protected $signature = 'maintenance:audit
        {--verify-files : Periksa integritas file privat}';

    protected $description = 'Audit integritas data maintenance tanpa mengubah data';

    public function handle(): int
    {
        $issues = 0;

        $flag = function (string $type, int|string $id) use (&$issues): void {
            $issues++;
            $this->error($type.': '.$id);
        };

        DB::transaction(function () use ($flag): void {
            $asOf = CarbonImmutable::now('UTC')->startOfSecond();

            $definitions = [
                'request_history' => [
                    MaintenanceRequest::class,
                    ResolveMaintenanceRequestState::class,
                ],
                'work_order_history' => [
                    MaintenanceWorkOrder::class,
                    ResolveMaintenanceWorkOrderState::class,
                ],
                'vehicle_loan_history' => [
                    MaintenanceVehicleLoan::class,
                    ResolveMaintenanceVehicleLoanState::class,
                ],
            ];

            foreach ($definitions as $type => [$model, $resolver]) {
                $service = app($resolver);

                foreach ($model::query()->lazyById(100) as $row) {
                    $state = $service->resolve($row, $asOf);

                    if ($state['status'] === 'unknown') {
                        $flag($type, $row->id);
                    }
                }
            }

            $disposalResolver = app(
                ResolveMaintenanceAssetDisposalState::class
            );

            foreach (
                MaintenanceAssetDisposal::query()
                    ->lazyById(100) as $disposal
            ) {
                if (
                    $disposalResolver->resolve($disposal)['status']
                    === 'unknown'
                ) {
                    $flag('disposal_history', $disposal->id);
                }
            }

            $scopeResolver = app(
                ResolveMaintenanceCompanyScope::class
            );

            $scopes = DB::table('maintenance_user_company_scopes')
                ->select('user_id', 'company_id')
                ->distinct()
                ->get();

            foreach ($scopes as $scope) {
                $history = $scopeResolver->history(
                    (int) $scope->user_id,
                    (int) $scope->company_id
                );

                if (! $history['valid']) {
                    $flag(
                        'company_scope_history',
                        $scope->user_id.':'.$scope->company_id
                    );
                }
            }

            foreach (DB::table('maintenance_company_scope_modes')->distinct()->pluck('user_id') as $userId) {
                if (! $scopeResolver->modeHistory((int) $userId)['valid']) {
                    $flag('company_scope_mode_history', $userId);
                }
            }

            $facilities = DB::table('maintenance_facility_checks as c')
                ->leftJoin(
                    'maintenance_facility_check_events as e',
                    'e.check_id',
                    '=',
                    'c.id'
                )
                ->select([
                    'c.id',
                    'c.status',
                    'c.assigned_to',
                    'c.created_at',
                    'e.id as event_id',
                    'e.event_type',
                    'e.actor_id',
                    'e.created_at as event_at',
                ]);

            foreach (
                $facilities->lazyById(100, 'c.id', 'id') as $row
            ) {
                $valid = match ($row->status) {
                    'scheduled' => $row->event_id === null,
                    'completed' => $row->event_type === 'complete'
                        && (int) $row->actor_id === (int) $row->assigned_to,
                    'cancelled' => $row->event_type === 'cancel',
                    default => false,
                };

                if (
                    ! $valid
                    || (
                        $row->event_id !== null
                        && $row->event_at < $row->created_at
                    )
                ) {
                    $flag('facility_history', $row->id);
                }
            }

            $leases = DB::table('maintenance_leases')
                ->lazyById(100);

            foreach ($leases as $lease) {
                $terms = DB::table('maintenance_lease_terms')
                    ->where('lease_id', $lease->id)
                    ->orderBy('sequence_no')
                    ->get();

                if ($terms->isEmpty()) {
                    $flag('lease_without_terms', $lease->id);

                    continue;
                }

                $sequence = 0;
                $previousDate = null;

                foreach ($terms as $term) {
                    $sequence++;

                    if (
                        (int) $term->sequence_no !== $sequence
                        || (
                            $previousDate !== null
                            && $term->due_date <= $previousDate
                        )
                    ) {
                        $flag('lease_term_history', $term->id);
                    }

                    $previousDate = $term->due_date;
                }
            }
        }, attempts: 1);

        if ($this->option('verify-files')) {
            $storage = app(MaintenanceDocumentFileStorage::class);

            foreach (
                [
                    MaintenanceDocumentFile::class,
                    MaintenanceWorkOrderEvidence::class,
                    MaintenanceLeaseFile::class,
                ] as $model
            ) {
                foreach ($model::query()->lazyById(100) as $file) {
                    try {
                        $storage->verifiedBytes($file);
                    } catch (MaintenanceDocumentFileException $exception) {
                        $flag(
                            class_basename($model).':'.$exception->reasonCode,
                            $file->id
                        );
                    }
                }
            }
        } else {
            $this->warn(
                'Verifikasi file dilewati. Gunakan --verify-files.'
            );
        }

        if ($issues > 0) {
            $this->error("Audit gagal: {$issues} temuan.");

            return self::FAILURE;
        }

        $this->info('Maintenance integrity audit: PASS');

        return self::SUCCESS;
    }
}
