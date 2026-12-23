<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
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

final class AssignMaintenanceWorkOrder
{
    public function execute(string $workOrderId, string $operation, array $data, User $actor): array
    {
        $from = match ($operation) {
            'assign' => 'draft',
            'reassign' => 'assigned',
            default => throw new InvalidArgumentException('Invalid assignment operation.'),
        };
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize('assign', MaintenanceWorkOrder::class);
        $data = OperationalCalendarInput::validate($data, [
            'assignee_id' => ['required', 'integer', 'min:1'],
            'expected_sequence_no' => ['required', 'integer', 'between:0,4294967294'],
            'planned_at' => ['required', 'string', 'date_format:Y-m-d\\TH:i:sP'],
            'execution_mode' => ['required', 'string', 'in:internal,vendor'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        foreach (['assignee_id', 'expected_sequence_no'] as $field) {
            if (! is_int($data[$field])) {
                throw ValidationException::withMessages([$field => ['Gunakan integer JSON.']]);
            }
        }
        $planned = CarbonImmutable::createFromFormat('!Y-m-d\\TH:i:sP', $data['planned_at'])->utc();
        if ($planned->year < 1000 || $planned->year > 9999) {
            throw ValidationException::withMessages(['planned_at' => ['Tanggal di luar rentang yang didukung.']]);
        }
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;
        $picId = $data['assignee_id'];

        $write = function (bool $replayOnly) use ($workOrderId, $operation, $from, $data, $planned, $key, $actorId, $picId): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            // Hint only; the locked rows below are authoritative.
            $hint = MaintenanceWorkOrder::query()->find($workOrderId);
            $asset = $hint === null ? null : MaintenanceAsset::query()->sharedLock()->find($hint->asset_id);
            if ($asset !== null) {
                Company::query()->sharedLock()->findOrFail($asset->company_id);
            }
            // Common order: asset -> company -> sorted users -> request ->
            // request ledger -> WO header -> WO events.
            $users = User::query()->whereIn('id', array_values(array_unique([$actorId, $picId])))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $fresh = $users->get($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize('assign', MaintenanceWorkOrder::class);
            if ($hint === null) {
                abort(404);
            }
            if ($hint->request_id === null) {
                throw new MaintenanceRequestConflict('Work Order belum mendukung penugasan.');
            }
            $parent = MaintenanceRequest::query()->lockForUpdate()->findOrFail($hint->request_id);
            if ($parent->source_system !== 'local' || $parent->requester_id === null
                || (int) $parent->requester_id !== (int) $parent->recorded_by) {
                throw new MaintenanceRequestConflict('Work Order belum mendukung penugasan.');
            }

            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $requestState = app(ResolveMaintenanceRequestState::class)->resolve($parent, $at, lockForUpdate: true);
            if ($requestState['status'] === 'unknown') {
                throw new MaintenanceRequestConflict('Histori pengajuan atau Work Order tidak konsisten.');
            }
            $wo = MaintenanceWorkOrder::query()->lockForUpdate()->findOrFail($workOrderId);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $wo->company_id);
            if ((int) $wo->request_id !== (int) $parent->id
                || (int) $wo->asset_id !== $requestState['reviewed_asset_id']
                || (int) $wo->company_id !== $requestState['reviewed_company_id']
                || $wo->work_type !== 'corrective') {
                throw new MaintenanceRequestConflict('Histori pengajuan atau Work Order tidak konsisten.');
            }
            $resolver = app(ResolveMaintenanceWorkOrderState::class);
            $state = $resolver->resolve($wo, $at, lockForUpdate: true);
            if ($state['status'] === 'unknown') {
                throw new MaintenanceRequestConflict('Histori Work Order tidak konsisten.');
            }
            $fingerprint = hash('sha256', json_encode([
                'maintenance-work-order:assignment:v1', (string) $wo->id, $operation, $actorId,
                $picId, $data['expected_sequence_no'], $planned->toISOString(), $data['execution_mode'], $data['reason'],
            ], JSON_THROW_ON_ERROR));

            // Event keys are unique within the WO event ledger. Replay
            // acknowledges the original event, even after later reassignment.
            $existing = MaintenanceWorkOrderEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->work_order_id !== (int) $wo->id
                    || (int) $existing->actor_id !== $actorId || $existing->event_type !== $operation
                    || $existing->from_status !== $from || $existing->to_status !== 'assigned'
                    || $existing->sequence_no !== $data['expected_sequence_no'] + 1
                    || (int) $existing->assignee_id !== $picId
                    || ! $existing->planned_at?->equalTo($planned)
                    || $existing->execution_mode !== $data['execution_mode']
                    || $existing->reason !== $data['reason']
                    || ! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new MaintenanceRequestConflict('Identitas penugasan sudah digunakan atau tidak konsisten.');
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
            $pic = $users->get($picId);
            if ($pic === null || ! Gate::forUser($pic)->allows('receiveAssignment', MaintenanceWorkOrder::class)) {
                throw ValidationException::withMessages(['assignee_id' => ['PIC tidak memenuhi syarat penugasan.']]);
            }
            if ($operation === 'reassign' && $state['assignee_id'] === $picId
                && $state['planned_at'] === $planned->toISOString()
                && $state['execution_mode'] === $data['execution_mode']) {
                throw new MaintenanceRequestConflict('Penugasan tidak berubah.');
            }
            $event = new MaintenanceWorkOrderEvent;
            $event->forceFill([
                'work_order_id' => $wo->id, 'sequence_no' => $state['sequence_no'] + 1,
                'event_type' => $operation, 'from_status' => $from, 'to_status' => 'assigned',
                'actor_id' => $actorId, 'assignee_id' => $picId, 'planned_at' => $planned,
                'execution_mode' => $data['execution_mode'], 'reason' => $data['reason'],
                'created_at' => $at, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();

            // Keep the guarded model immutable outside workflow Actions.
            // Only this cached status may change, under the locked parent and
            // in the same transaction as its appended event.
            if ($operation === 'assign') {
                $updated = DB::table('maintenance_work_orders')->where('id', $wo->id)
                    ->where('status', 'draft')->update(['status' => 'assigned']);
                if ($updated !== 1) {
                    throw new MaintenanceRequestConflict('Status Work Order telah berubah.');
                }
            }
            $after = $resolver->resolve($wo, $at, lockForUpdate: true);
            if ($after['status'] !== 'assigned' || $after['sequence_no'] !== $event->sequence_no
                || $after['assignee_id'] !== $picId) {
                throw new MaintenanceRequestConflict('Histori penugasan tidak konsisten.');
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
