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
use Illuminate\Validation\ValidationException;

final class ReviewMaintenanceRequest
{
    public function execute(string $requestId, array $data, User $actor): array
    {
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($fresh)->authorize('review', MaintenanceRequest::class);
        if (isset($data['asset_id']) && ! is_int($data['asset_id'])) {
            throw ValidationException::withMessages(['asset_id' => ['ID aset harus integer.']]);
        }
        if (isset($data['reason']) && is_string($data['reason'])) {
            $data['reason'] = trim($data['reason']);
        }
        $data = OperationalCalendarInput::validate($data, [
            'asset_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;
        $write = function (bool $replayOnly) use ($requestId, $data, $key, $actorId): ?array {
            // Match intake lock order: asset, company, actor, request.
            $asset = MaintenanceAsset::query()->sharedLock()->find($data['asset_id']);
            if ($asset !== null) {
                Company::query()->sharedLock()->findOrFail($asset->company_id);
            }
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize('review', MaintenanceRequest::class);
            if ($asset !== null) {
                app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $asset->company_id);
            }
            $row = MaintenanceRequest::query()->lockForUpdate()->findOrFail($requestId);
            // External intake and delegated reports remain outside this provisional workflow.
            if ($row->source_system !== 'local' || $row->requester_id === null
                || (int) $row->requester_id !== (int) $row->recorded_by) {
                throw new MaintenanceRequestConflict('Pengajuan tidak dapat direview.');
            }
            if (in_array($actorId, [(int) $row->requester_id, (int) $row->recorded_by], true)) {
                throw new AuthorizationException;
            }
            app(ResolveMaintenanceCompanyScope::class)->requireRequestCompany($fresh, $row->reported_company_id === null ? null : (int) $row->reported_company_id);
            $fingerprint = hash('sha256', json_encode([
                'maintenance-request:review:v1', (string) $row->id, $actorId,
                $data['asset_id'], $data['reason'],
            ], JSON_THROW_ON_ERROR));
            $existing = MaintenanceRequestTransition::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->request_id !== (int) $row->id
                    || (int) $existing->actor_id !== $actorId
                    || $existing->to_status !== 'reviewed'
                    || ! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new MaintenanceRequestConflict('Identitas review sudah digunakan atau tidak konsisten.');
                }

                return ['event' => $existing, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $state = app(ResolveMaintenanceRequestState::class)->resolve($row, $at, lockForUpdate: true);
            if ($state['status'] !== 'requested') {
                throw new MaintenanceRequestConflict('Status pengajuan tidak dapat direview.');
            }
            if ($asset === null || ! $asset->is_active) {
                throw ValidationException::withMessages(['asset_id' => ['Aset tidak tersedia atau tidak aktif.']]);
            }
            $event = new MaintenanceRequestTransition;
            $event->forceFill([
                'request_id' => $row->id,
                'sequence_no' => 1,
                'from_status' => 'requested',
                'to_status' => 'reviewed',
                'reviewed_asset_id' => $asset->id,
                'reviewed_company_id' => $asset->company_id,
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
