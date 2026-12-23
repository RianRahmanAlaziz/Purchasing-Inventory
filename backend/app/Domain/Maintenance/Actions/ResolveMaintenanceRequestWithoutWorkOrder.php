<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Company\Models\Company;
use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceRequestTransition;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Support\OperationalCalendarInput;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ResolveMaintenanceRequestWithoutWorkOrder
{
    public function execute(string $requestId, array $data, User $actor): array
    {
        $ability = 'resolveWithoutWorkOrder';
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize($ability, MaintenanceRequest::class);
        if (isset($data['reason']) && is_string($data['reason'])) {
            $data['reason'] = trim($data['reason']);
        }
        if (isset($data['resolution_note']) && is_string($data['resolution_note'])) {
            $data['resolution_note'] = trim($data['resolution_note']);
        }
        $data = OperationalCalendarInput::validate($data, [
            'reason' => ['required', 'string', 'max:2000'],
            'resolution_note' => ['required', 'string', 'max:5000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;

        $write = function (bool $replayOnly) use ($requestId, $ability, $data, $key, $actorId): ?array {
            // The review row is immutable. This preliminary lookup is only a
            // lock-order hint, not authorization or proof of current state.
            $hint = MaintenanceRequestTransition::query()->where('request_id', $requestId)
                ->where('sequence_no', 1)->first();
            $asset = $hint?->reviewed_asset_id === null ? null
                : MaintenanceAsset::query()->sharedLock()->find($hint->reviewed_asset_id);
            if ($asset !== null) {
                Company::query()->sharedLock()->findOrFail($asset->company_id);
            }
            // Asset -> company -> actor -> request -> transition ledger.
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize($ability, MaintenanceRequest::class);
            $row = MaintenanceRequest::query()->lockForUpdate()->findOrFail($requestId);
            if ($asset !== null) {
                app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $asset->company_id);
            }
            if ($row->source_system !== 'local' || $row->requester_id === null
                || (int) $row->requester_id !== (int) $row->recorded_by) {
                throw new MaintenanceRequestConflict('Pengajuan tidak dapat ditutup tanpa WO.');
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
                'maintenance-request:resolve-without-wo:v1', (string) $row->id, $actorId,
                $data['reason'], $data['resolution_note'],
            ], JSON_THROW_ON_ERROR));

            $existing = MaintenanceRequestTransition::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->request_id !== (int) $row->id
                    || (int) $existing->actor_id !== $actorId
                    || $existing->from_status !== 'approved'
                    || $existing->to_status !== 'closed_without_wo' || $existing->reason !== $data['reason']
                    || $existing->resolution_note !== $data['resolution_note']
                    || ! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new MaintenanceRequestConflict('Identitas penyelesaian sudah digunakan atau tidak konsisten.');
                }

                // Acknowledge the recorded closure, not a new validation of current asset scope.
                return ['event' => $existing, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($state['status'] !== 'approved') {
                throw new MaintenanceRequestConflict('Status pengajuan tidak dapat ditutup tanpa WO.');
            }
            if ($asset === null || ! $asset->is_active
                || (int) $asset->id !== $state['reviewed_asset_id']
                || (int) $asset->company_id !== $state['reviewed_company_id']) {
                throw new MaintenanceRequestConflict('Aset atau kepemilikan hasil review tidak lagi valid.');
            }

            // Current ledger projection excludes converted requests and orphan WO headers.
            $event = new MaintenanceRequestTransition;
            $event->forceFill([
                'request_id' => $row->id,
                'sequence_no' => $state['sequence_no'] + 1,
                'from_status' => 'approved',
                'to_status' => 'closed_without_wo',
                'actor_id' => $actorId,
                'reason' => $data['reason'],
                'resolution_note' => $data['resolution_note'],
                'created_at' => $at,
                'idempotency_key' => $key,
                'fingerprint' => $fingerprint,
            ])->save();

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
