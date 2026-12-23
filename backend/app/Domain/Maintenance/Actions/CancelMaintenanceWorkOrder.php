<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Models\MaintenancePartIssue;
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

final class CancelMaintenanceWorkOrder
{
    public function execute(string $workOrderId, array $data, User $actor): array
    {
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize('cancel', MaintenanceWorkOrder::class);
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

        $write = function (bool $replayOnly) use ($workOrderId, $data, $key, $actorId): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            $hint = MaintenanceWorkOrder::query()->find($workOrderId);
            // Release unstarted work without recertifying asset master.
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize('cancel', MaintenanceWorkOrder::class);
            if ($hint === null) {
                abort(404);
            }
            if ($hint->request_id === null) {
                throw new MaintenanceRequestConflict('Work Order belum mendukung pembatalan.');
            }
            $parent = MaintenanceRequest::query()->lockForUpdate()->findOrFail($hint->request_id);
            if ($parent->source_system !== 'local' || $parent->requester_id === null
                || (int) $parent->requester_id !== (int) $parent->recorded_by) {
                throw new MaintenanceRequestConflict('Work Order belum mendukung pembatalan.');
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
            $fingerprint = hash('sha256', json_encode([
                'maintenance-work-order:cancel:v1', (string) $wo->id, $actorId,
                $data['expected_sequence_no'], $data['reason'],
            ], JSON_THROW_ON_ERROR));

            $linked = MaintenanceRequestTransition::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            $existing = MaintenanceWorkOrderEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null || $linked !== null) {
                if ($existing === null || $linked === null
                    || (int) $existing->work_order_id !== (int) $wo->id
                    || (int) $existing->actor_id !== $actorId
                    || $existing->event_type !== 'cancel' || $existing->to_status !== 'cancelled'
                    || ! in_array($existing->from_status, ['draft', 'assigned'], true)
                    || $existing->sequence_no !== $data['expected_sequence_no'] + 1
                    || $existing->reason !== $data['reason'] || ! hash_equals($existing->fingerprint, $fingerprint)
                    || (int) $linked->request_id !== (int) $parent->id
                    || (int) $linked->work_order_id !== (int) $wo->id
                    || $linked->from_status !== 'converted_to_work_order' || $linked->to_status !== 'approved'
                    || ! hash_equals($linked->fingerprint, $fingerprint)
                    || $state['status'] !== 'cancelled') {
                    throw new MaintenanceRequestConflict('Identitas pembatalan sudah digunakan atau tidak konsisten.');
                }

                return ['event' => $existing, 'request_event' => $linked, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($requestState['status'] !== 'converted_to_work_order'
                || ! in_array($state['status'], ['draft', 'assigned'], true) || $state['started_at'] !== null || $state['sequence_no'] !== $data['expected_sequence_no']) {
                throw new MaintenanceRequestConflict('Status atau urutan Work Order telah berubah.');
            }
            // Any physical part transaction forbids ordinary cancellation,
            // even if a malformed history claims the work never started.
            // The parent/WO is already locked, same as the issue service.
            $partIds = $wo->parts()->lockForUpdate()->pluck('id');
            if (MaintenancePartIssue::query()->whereIn('work_order_part_id', $partIds)
                ->lockForUpdate()->first() !== null) {
                throw new MaintenanceRequestConflict('Work Order memiliki histori transaksi spare part.');
            }
            $event = new MaintenanceWorkOrderEvent;
            $event->forceFill([
                'work_order_id' => $wo->id, 'sequence_no' => $state['sequence_no'] + 1,
                'event_type' => 'cancel', 'from_status' => $state['status'], 'to_status' => 'cancelled',
                'actor_id' => $actorId, 'reason' => $data['reason'],
                'created_at' => $at, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();
            $updated = DB::table('maintenance_work_orders')->where('id', $wo->id)
                ->where('status', $state['status'])->update(['status' => 'cancelled']);
            if ($updated !== 1) {
                throw new MaintenanceRequestConflict('Status Work Order telah berubah.');
            }
            $linked = new MaintenanceRequestTransition;
            $linked->forceFill([
                'request_id' => $parent->id, 'sequence_no' => $requestState['sequence_no'] + 1,
                'from_status' => 'converted_to_work_order', 'to_status' => 'approved',
                'work_order_id' => $wo->id, 'actor_id' => $actorId, 'reason' => $data['reason'],
                'created_at' => $at, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();
            $after = $resolver->resolve($wo, $at, lockForUpdate: true);
            $parentAfter = $requestResolver->resolve($parent, $at, lockForUpdate: true);
            if ($after['status'] !== 'cancelled' || $after['sequence_no'] !== $event->sequence_no
                || $parentAfter['status'] !== 'approved') {
                throw new MaintenanceRequestConflict('Histori pembatalan tidak konsisten.');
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
