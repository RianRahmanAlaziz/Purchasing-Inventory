<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetConflictGuard;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class ConvertMaintenanceRequestToWorkOrder
{
    public function execute(string $requestId, array $data, User $actor): array
    {
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize('convertToWorkOrder', MaintenanceRequest::class);
        foreach (['reason', 'scope_description'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        $data = OperationalCalendarInput::validate($data, [
            'reason' => ['required', 'string', 'max:2000'],
            'scope_description' => ['required', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;

        $write = function (bool $replayOnly) use ($requestId, $data, $key, $actorId): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            // Immutable review is only a lock-order hint.
            $hint = MaintenanceRequestTransition::query()->where('request_id', $requestId)
                ->where('sequence_no', 1)->first();
            $asset = $hint?->reviewed_asset_id === null ? null
                : MaintenanceAsset::query()->sharedLock()->find($hint->reviewed_asset_id);
            if ($asset !== null) {
                Company::query()->sharedLock()->findOrFail($asset->company_id);
            }
            // Asset -> company -> actor -> request -> request ledger -> WO.
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize('convertToWorkOrder', MaintenanceRequest::class);
            $row = MaintenanceRequest::query()->lockForUpdate()->findOrFail($requestId);
            if ($asset !== null) {
                app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $asset->company_id);
            }
            if ($row->source_system !== 'local' || $row->requester_id === null
                || (int) $row->requester_id !== (int) $row->recorded_by) {
                throw new MaintenanceRequestConflict('Pengajuan tidak dapat dikonversi.');
            }
            if (in_array($actorId, [(int) $row->requester_id, (int) $row->recorded_by], true)) {
                throw new AuthorizationException;
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $state = app(ResolveMaintenanceRequestState::class)->resolve($row, $at, lockForUpdate: true);
            if ($state['status'] === 'unknown') {
                throw new MaintenanceRequestConflict('Histori pengajuan tidak konsisten.');
            }
            app(ResolveMaintenanceCompanyScope::class)->requireRequestCompany($fresh, $state['reviewed_company_id'] === null ? null : (int) $state['reviewed_company_id']);
            $fingerprint = hash('sha256', json_encode([
                'maintenance-request:convert-to-work-order:v1', (string) $row->id, $actorId,
                $data['reason'], $data['scope_description'],
            ], JSON_THROW_ON_ERROR));

            $event = MaintenanceRequestTransition::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            $wo = MaintenanceWorkOrder::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($event !== null || $wo !== null) {
                if ($event === null || $wo === null
                    || (int) $event->request_id !== (int) $row->id
                    || (int) $event->actor_id !== $actorId
                    || $event->from_status !== 'approved'
                    || $event->to_status !== 'converted_to_work_order'
                    || (int) $event->work_order_id !== (int) $wo->id
                    || (int) $wo->request_id !== (int) $row->id
                    || (int) $wo->created_by !== $actorId
                    || $wo->work_type !== 'corrective'
                    || $event->reason !== $data['reason']
                    || $wo->scope_description !== $data['scope_description']
                    || ! hash_equals($event->fingerprint, $fingerprint)
                    || ! hash_equals($wo->fingerprint, $fingerprint)) {
                    throw new MaintenanceRequestConflict('Identitas konversi sudah digunakan atau tidak konsisten.');
                }

                return ['event' => $event, 'work_order' => $wo, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($state['status'] !== 'approved') {
                throw new MaintenanceRequestConflict('Status pengajuan tidak dapat dikonversi.');
            }
            if ($asset === null || ! $asset->is_active
                || (int) $asset->id !== $state['reviewed_asset_id']
                || (int) $asset->company_id !== $state['reviewed_company_id']) {
                throw new MaintenanceRequestConflict('Aset atau kepemilikan hasil review tidak lagi valid.');
            }

            if (config('asset_integration.conflict_guard_enabled', false)) {
                try {
                    app(AssetConflictGuard::class)->assertWorkOrderInventoryAllowed((int) $asset->id);
                } catch (StockConflictException $e) {
                    throw new MaintenanceRequestConflict($e->getMessage());
                }
            }
            $wo = new MaintenanceWorkOrder;
            $wo->forceFill([
                'work_order_no' => 'WO-'.Str::ulid(),
                'request_id' => $row->id, 'asset_id' => $asset->id,
                'company_id' => $asset->company_id, 'work_type' => 'corrective',
                'status' => 'draft', 'scope_description' => $data['scope_description'],
                'created_by' => $actorId, 'created_at' => $at,
                'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();
            $event = new MaintenanceRequestTransition;
            $event->forceFill([
                'request_id' => $row->id, 'sequence_no' => $state['sequence_no'] + 1,
                'from_status' => 'approved', 'to_status' => 'converted_to_work_order',
                'work_order_id' => $wo->id, 'actor_id' => $actorId,
                'reason' => $data['reason'], 'created_at' => $at,
                'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();

            $after = app(ResolveMaintenanceRequestState::class)->resolve($row, $at, lockForUpdate: true);
            if ($after['status'] !== 'converted_to_work_order') {
                throw new MaintenanceRequestConflict('Histori konversi tidak konsisten.');
            }

            return ['event' => $event->refresh(), 'work_order' => $wo->refresh(), 'replayed' => false];
        };

        try {
            return DB::transaction(fn () => $write(false), attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $result = DB::transaction(fn () => $write(true), attempts: 3);
            if ($result !== null) {
                return $result;
            }
            throw $exception;
        }
    }
}
