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
use InvalidArgumentException;

final class DecideMaintenanceRequest
{
    public function execute(string $requestId, string $decision, array $data, User $actor): array
    {
        $ability = match ($decision) {
            'approved' => 'approve',
            'rejected' => 'reject',
            default => throw new InvalidArgumentException('Unsupported maintenance request decision.'),
        };
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize($ability, MaintenanceRequest::class);
        if (isset($data['reason']) && is_string($data['reason'])) {
            $data['reason'] = trim($data['reason']);
        }
        $data = OperationalCalendarInput::validate($data, [
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;

        $write = function (bool $replayOnly) use ($requestId, $decision, $ability, $data, $key, $actorId): ?array {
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
            if ($asset !== null) {
                app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $asset->company_id);
            }
            $row = MaintenanceRequest::query()->lockForUpdate()->findOrFail($requestId);
            if ($row->source_system !== 'local' || $row->requester_id === null
                || (int) $row->requester_id !== (int) $row->recorded_by) {
                throw new MaintenanceRequestConflict('Pengajuan tidak dapat diputuskan.');
            }
            if (in_array($actorId, [(int) $row->requester_id, (int) $row->recorded_by], true)) {
                throw new AuthorizationException;
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $state = app(ResolveMaintenanceRequestState::class)->resolve($row, $at, lockForUpdate: true);
            if ($state['status'] === 'unknown') {
                throw new MaintenanceRequestConflict('Histori pengajuan tidak konsisten.');
            }
            if ($state['reviewed_by'] !== null && $actorId === $state['reviewed_by']) {
                throw new AuthorizationException;
            }
            app(ResolveMaintenanceCompanyScope::class)->requireRequestCompany($fresh, $state['reviewed_company_id'] === null ? null : (int) $state['reviewed_company_id']);
            $fingerprint = hash('sha256', json_encode([
                'maintenance-request:decision:v1', (string) $row->id, $actorId,
                $decision, $data['reason'],
            ], JSON_THROW_ON_ERROR));

            $existing = MaintenanceRequestTransition::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->request_id !== (int) $row->id
                    || (int) $existing->actor_id !== $actorId
                    || $existing->sequence_no !== 2 || $existing->from_status !== 'reviewed'
                    || $existing->to_status !== $decision || $existing->reason !== $data['reason']
                    || ! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new MaintenanceRequestConflict('Identitas keputusan sudah digunakan atau tidak konsisten.');
                }

                // Acknowledge the recorded decision, not a new approval of current asset scope.
                return ['event' => $existing, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($state['status'] !== 'reviewed') {
                throw new MaintenanceRequestConflict('Status pengajuan tidak dapat diputuskan.');
            }
            if ($asset === null || ! $asset->is_active
                || (int) $asset->id !== $state['reviewed_asset_id']
                || (int) $asset->company_id !== $state['reviewed_company_id']) {
                throw new MaintenanceRequestConflict('Aset atau kepemilikan hasil review tidak lagi valid.');
            }

            $event = new MaintenanceRequestTransition;
            $event->forceFill([
                'request_id' => $row->id,
                'sequence_no' => 2,
                'from_status' => 'reviewed',
                'to_status' => $decision,
                'actor_id' => $actorId,
                'reason' => $data['reason'],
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
