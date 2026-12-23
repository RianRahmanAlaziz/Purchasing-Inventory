<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvent;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class VerifyMaintenanceWorkOrder
{
    public function execute(string $workOrderId, string $operation, array $data, User $actor): array
    {
        [$ability, $to] = match ($operation) {
            'return_for_rework' => ['returnForRework', 'in_progress'],
            'close' => ['close', 'closed'],
            default => throw new InvalidArgumentException('Invalid verification operation.'),
        };
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize($ability, MaintenanceWorkOrder::class);
        $data = OperationalCalendarInput::validate($data, [
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        if (! is_int($data['expected_sequence_no'])) {
            throw ValidationException::withMessages(['expected_sequence_no' => ['Gunakan integer JSON.']]);
        }
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;

        $write = function (bool $replayOnly) use ($workOrderId, $operation, $ability, $to, $data, $key, $actorId): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            $hint = MaintenanceWorkOrder::query()->find($workOrderId);
            $asset = $hint === null ? null : MaintenanceAsset::query()->sharedLock()->find($hint->asset_id);
            if ($asset !== null) {
                Company::query()->sharedLock()->findOrFail($asset->company_id);
            }
            // Common lock order: asset -> company -> actor -> request ->
            // request ledger -> WO header -> WO event ledger.
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize($ability, MaintenanceWorkOrder::class);
            if ($hint === null) {
                abort(404);
            }
            if ($hint->request_id === null) {
                throw new MaintenanceRequestConflict('Work Order belum mendukung verifikasi.');
            }
            $parent = MaintenanceRequest::query()->lockForUpdate()->findOrFail($hint->request_id);
            if ($parent->source_system !== 'local' || $parent->requester_id === null
                || (int) $parent->requester_id !== (int) $parent->recorded_by) {
                throw new MaintenanceRequestConflict('Work Order belum mendukung verifikasi.');
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $requestResolver = app(ResolveMaintenanceRequestState::class);
            $requestState = $requestResolver->resolve($parent, $at, lockForUpdate: true);
            $wo = MaintenanceWorkOrder::query()->lockForUpdate()->findOrFail($workOrderId);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $wo->company_id);
            $resolver = app(ResolveMaintenanceWorkOrderState::class);
            $state = $resolver->resolve($wo, $at, lockForUpdate: true);
            if ($requestState['status'] === 'unknown'
                || (int) $wo->request_id !== (int) $parent->id
                || (int) $wo->asset_id !== $requestState['reviewed_asset_id']
                || (int) $wo->company_id !== $requestState['reviewed_company_id']
                || $wo->work_type !== 'corrective' || $state['status'] === 'unknown') {
                throw new MaintenanceRequestConflict('Histori pengajuan atau Work Order tidak konsisten.');
            }
            if (in_array($actorId, [$state['assignee_id'], $state['started_by'], $state['last_completed_by']], true)) {
                throw new AuthorizationException;
            }
            $fingerprint = hash('sha256', json_encode([
                'maintenance-work-order:verification:v1', (string) $wo->id, $operation, $actorId,
                $data['expected_sequence_no'], $data['reason'],
            ], JSON_THROW_ON_ERROR));

            $linked = $operation === 'close'
                ? MaintenanceRequestTransition::query()->where('idempotency_key', $key)->lockForUpdate()->first()
                : null;
            $existing = MaintenanceWorkOrderEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null || $linked !== null) {
                if ($existing === null || (int) $existing->work_order_id !== (int) $wo->id
                    || (int) $existing->actor_id !== $actorId || $existing->event_type !== $operation
                    || $existing->from_status !== 'completed' || $existing->to_status !== $to
                    || $existing->sequence_no !== $data['expected_sequence_no'] + 1
                    || $existing->reason !== $data['reason'] || ! hash_equals($existing->fingerprint, $fingerprint)
                    || ($operation === 'close' && ($linked === null
                        || (int) $linked->request_id !== (int) $parent->id
                        || (int) $linked->work_order_id !== (int) $wo->id
                        || $linked->to_status !== 'closed'
                        || $requestState['status'] !== 'closed'
                        || ! hash_equals($linked->fingerprint, $fingerprint)))) {
                    throw new MaintenanceRequestConflict('Identitas verifikasi sudah digunakan atau tidak konsisten.');
                }

                return ['event' => $existing, 'request_event' => $linked, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($requestState['status'] !== 'converted_to_work_order'
                || $state['status'] !== 'completed' || $state['sequence_no'] !== $data['expected_sequence_no']) {
                throw new MaintenanceRequestConflict('Status atau urutan Work Order telah berubah.');
            }
            if ($asset === null || ! $asset->is_active
                || (int) $asset->id !== (int) $wo->asset_id
                || (int) $asset->company_id !== (int) $wo->company_id) {
                throw new MaintenanceRequestConflict('Aset atau kepemilikan Work Order tidak lagi valid.');
            }

            $event = new MaintenanceWorkOrderEvent;
            $event->forceFill([
                'work_order_id' => $wo->id, 'sequence_no' => $state['sequence_no'] + 1,
                'event_type' => $operation, 'from_status' => 'completed', 'to_status' => $to,
                'actor_id' => $actorId, 'reason' => $data['reason'],
                'created_at' => $at, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();
            $updated = DB::table('maintenance_work_orders')->where('id', $wo->id)
                ->where('status', 'completed')->update(['status' => $to]);
            if ($updated !== 1) {
                throw new MaintenanceRequestConflict('Status Work Order telah berubah.');
            }
            if ($operation === 'close') {
                $linked = new MaintenanceRequestTransition;
                $linked->forceFill([
                    'request_id' => $parent->id, 'sequence_no' => $requestState['sequence_no'] + 1,
                    'from_status' => 'converted_to_work_order', 'to_status' => 'closed',
                    'work_order_id' => $wo->id, 'actor_id' => $actorId, 'reason' => $data['reason'],
                    'created_at' => $at, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
                ])->save();
            }
            $after = $resolver->resolve($wo, $at, lockForUpdate: true);
            $parentAfter = $requestResolver->resolve($parent, $at, lockForUpdate: true);
            if ($after['status'] !== $to || $after['sequence_no'] !== $event->sequence_no
                || $parentAfter['status'] !== ($operation === 'close' ? 'closed' : 'converted_to_work_order')) {
                throw new MaintenanceRequestConflict('Histori verifikasi tidak konsisten.');
            }

            return ['event' => $event->refresh(), 'request_event' => $linked?->refresh(), 'replayed' => false];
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
