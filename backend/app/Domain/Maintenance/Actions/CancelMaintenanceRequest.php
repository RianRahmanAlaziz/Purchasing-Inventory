<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Maintenance\Exceptions\MaintenanceRequestConflict;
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

final class CancelMaintenanceRequest
{
    public function execute(string $requestId, array $data, User $actor): array
    {
        $fresh = User::query()->find($actor->id);
        if ($fresh === null) {
            throw new AuthorizationException;
        }
        $this->authorizeAny($fresh);
        if (isset($data['reason']) && is_string($data['reason'])) {
            $data['reason'] = trim($data['reason']);
        }
        $data = OperationalCalendarInput::validate($data, [
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);
        $key = strtolower($data['idempotency_key']);
        $actorId = (int) $fresh->id;
        $write = function (bool $replayOnly) use ($requestId, $data, $key, $actorId): ?array {
            // Cancellation neither reads nor mutates current asset master data.
            // Actor -> request -> ledger is a subset of the common lock order.
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            $this->authorizeAny($fresh);
            $gate = Gate::forUser($fresh);
            $ownAllowed = $gate->allows('cancelOwn', MaintenanceRequest::class);
            $globalAllowed = $gate->allows('cancel', MaintenanceRequest::class);
            $requests = MaintenanceRequest::query();
            if (! $globalAllowed) {
                $requests->where('requester_id', $actorId);
            }
            $row = $requests->lockForUpdate()->findOrFail($requestId);
            if ($row->source_system !== 'local' || $row->requester_id === null
                || (int) $row->requester_id !== (int) $row->recorded_by) {
                throw new MaintenanceRequestConflict('Pengajuan tidak dapat dibatalkan.');
            }
            $isOwner = (int) $row->requester_id === $actorId;
            if ($isOwner ? ! $ownAllowed : ! $globalAllowed) {
                throw new AuthorizationException;
            }
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $state = app(ResolveMaintenanceRequestState::class)->resolve($row, $at, lockForUpdate: true);
            if ($state['status'] === 'unknown') {
                throw new MaintenanceRequestConflict('Histori pengajuan tidak konsisten.');
            }
            if (! $isOwner) {
                $companyId = $state['reviewed_company_id'] ?? $row->reported_company_id;
                $scope = app(ResolveMaintenanceCompanyScope::class);
                if ($companyId === null) {
                    abort_unless($scope->effectiveMode($fresh) === 'all', 403);
                } else {
                    $scope->requireCompany($fresh, (int) $companyId);
                }
            }
            $fingerprint = hash('sha256', json_encode([
                'maintenance-request:cancel:v1', (string) $row->id, $actorId, $data['reason'],
            ], JSON_THROW_ON_ERROR));
            $existing = MaintenanceRequestTransition::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                if ((int) $existing->request_id !== (int) $row->id
                    || (int) $existing->actor_id !== $actorId
                    || $existing->to_status !== 'cancelled'
                    || $existing->reason !== $data['reason']
                    || ! hash_equals($existing->fingerprint, $fingerprint)
                    || $state['status'] !== 'cancelled') {
                    throw new MaintenanceRequestConflict('Identitas pembatalan sudah digunakan atau tidak konsisten.');
                }
                if ($isOwner && $existing->from_status !== 'requested') {
                    throw new AuthorizationException;
                }

                return ['event' => $existing, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if (! in_array($state['status'], ['requested', 'reviewed', 'approved'], true)) {
                throw new MaintenanceRequestConflict('Status pengajuan tidak dapat dibatalkan.');
            }
            if ($isOwner && $state['status'] !== 'requested') {
                throw new AuthorizationException;
            }
            // Converted requests must be cancelled through the future WO workflow.
            $event = new MaintenanceRequestTransition;
            $event->forceFill([
                'request_id' => $row->id,
                'sequence_no' => $state['sequence_no'] + 1,
                'from_status' => $state['status'],
                'to_status' => 'cancelled',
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

    private function authorizeAny(User $actor): void
    {
        $gate = Gate::forUser($actor);
        if (! $gate->allows('cancelOwn', MaintenanceRequest::class)
            && ! $gate->allows('cancel', MaintenanceRequest::class)) {
            throw new AuthorizationException;
        }
    }
}
