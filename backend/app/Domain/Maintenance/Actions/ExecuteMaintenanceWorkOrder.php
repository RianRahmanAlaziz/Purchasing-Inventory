<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderEvent;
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

final class ExecuteMaintenanceWorkOrder
{
    public function execute(string $workOrderId, string $operation, array $data, User $actor): array
    {
        [$from, $to] = match ($operation) {
            'start' => ['assigned', 'in_progress'],
            'complete' => ['in_progress', 'completed'],
            default => throw new InvalidArgumentException('Invalid execution operation.'),
        };
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException();
        }
        Gate::forUser($fresh)->authorize($operation, MaintenanceWorkOrder::class);
        foreach (['actual_work', 'work_result'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
            }
        }
        $data = OperationalCalendarInput::validate($data, [
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
            ...($operation === 'complete' ? [
                'actual_work' => ['required', 'string', 'max:5000'],
                'work_result' => ['required', 'string', 'max:5000'],
            ] : []),
        ]);
        if (! is_int($data['expected_sequence_no'])) {
            throw ValidationException::withMessages(['expected_sequence_no' => ['Gunakan integer JSON.']]);
        }
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;
        $actualWork = $data['actual_work'] ?? null;
        $workResult = $data['work_result'] ?? null;

        $write = function (bool $replayOnly) use ($workOrderId, $operation, $from, $to, $data, $key, $actorId, $actualWork, $workResult): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) { app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire(); }
            // Preliminary hint only, never proof of assignment or scope.
            $hint = MaintenanceWorkOrder::query()->find($workOrderId);
            $asset = $hint === null ? null : MaintenanceAsset::query()->sharedLock()->find($hint->asset_id);
            if ($asset !== null) {
                Company::query()->sharedLock()->findOrFail($asset->company_id);
            }
            // Common lock order: asset -> company -> actor -> request ->
            // request ledger -> WO header -> WO event ledger.
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException();
            }
            Gate::forUser($fresh)->authorize($operation, MaintenanceWorkOrder::class);
            if ($hint === null) {
                abort(404);
            }
            if ($hint->request_id === null) {
                throw new AuthorizationException();
            }
            $parent = MaintenanceRequest::query()->lockForUpdate()->findOrFail($hint->request_id);
            if ($parent->source_system !== 'local' || $parent->requester_id === null
                || (int) $parent->requester_id !== (int) $parent->recorded_by) {
                throw new AuthorizationException();
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $requestState = app(ResolveMaintenanceRequestState::class)->resolve($parent, $at, lockForUpdate: true);
            $wo = MaintenanceWorkOrder::query()->lockForUpdate()->findOrFail($workOrderId);
            $resolver = app(ResolveMaintenanceWorkOrderState::class);
            $state = $resolver->resolve($wo, $at, lockForUpdate: true);

            // Execution authority does not confer global WO read access.
            // No event or state detail is disclosed without verified PIC scope.
            if ($requestState['status'] === 'unknown'
                || (int) $wo->request_id !== (int) $parent->id
                || (int) $wo->asset_id !== $requestState['reviewed_asset_id']
                || (int) $wo->company_id !== $requestState['reviewed_company_id']
                || $wo->work_type !== 'corrective' || $state['status'] === 'unknown'
                || $state['assignee_id'] !== $actorId) {
                throw new AuthorizationException();
            }
            $fingerprint = hash('sha256', json_encode([
                'maintenance-work-order:execution:v1', (string) $wo->id, $operation, $actorId,
                $data['expected_sequence_no'], $data['reason'], $actualWork, $workResult,
            ], JSON_THROW_ON_ERROR));
            $existing = MaintenanceWorkOrderEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->work_order_id !== (int) $wo->id
                    || (int) $existing->actor_id !== $actorId || $existing->event_type !== $operation
                    || $existing->from_status !== $from || $existing->to_status !== $to
                    || $existing->sequence_no !== $data['expected_sequence_no'] + 1
                    || $existing->reason !== $data['reason'] || $existing->actual_work !== $actualWork
                    || $existing->work_result !== $workResult || ! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new MaintenanceRequestConflict('Identitas pelaksanaan sudah digunakan atau tidak konsisten.');
                }

                return ['event' => $existing, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($state['status'] !== $from || $state['sequence_no'] !== $data['expected_sequence_no']) {
                throw new MaintenanceRequestConflict('Status atau urutan Work Order telah berubah.');
            }
            if ($asset === null || ! $asset->is_active
                || (int) $asset->id !== (int) $wo->asset_id
                || (int) $asset->company_id !== (int) $wo->company_id) {
                throw new MaintenanceRequestConflict('Aset atau kepemilikan Work Order tidak lagi valid.');
            }

            if ($operation === 'start') {
                if (config('asset_integration.conflict_guard_enabled', false)) {
                try { app(\App\Domain\Asset\Services\AssetConflictGuard::class)->assertWorkOrderInventoryAllowed((int) $asset->id); }
                catch (\App\Domain\Inventory\Exceptions\StockConflictException $e) { throw new MaintenanceRequestConflict($e->getMessage()); }
            }
            }
            $event = new MaintenanceWorkOrderEvent();
            $event->forceFill([
                'work_order_id' => $wo->id, 'sequence_no' => $state['sequence_no'] + 1,
                'event_type' => $operation, 'from_status' => $from, 'to_status' => $to,
                'actor_id' => $actorId, 'reason' => $data['reason'],
                'actual_work' => $actualWork, 'work_result' => $workResult,
                'created_at' => $at, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();
            $updated = DB::table('maintenance_work_orders')->where('id', $wo->id)
                ->where('status', $from)->update(['status' => $to]);
            if ($updated !== 1) {
                throw new MaintenanceRequestConflict('Status Work Order telah berubah.');
            }
            $after = $resolver->resolve($wo, $at, lockForUpdate: true);
            if ($after['status'] !== $to || $after['sequence_no'] !== $event->sequence_no
                || $after['assignee_id'] !== $actorId) {
                throw new MaintenanceRequestConflict('Histori pelaksanaan tidak konsisten.');
            }

            return ['event' => $event->refresh(), 'replayed' => false];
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
