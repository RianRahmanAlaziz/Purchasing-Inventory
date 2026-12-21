<?php

declare(strict_types=1);

namespace App\Domain\Distribution\Actions;

use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Distribution\Exceptions\DistributionConflict;
use App\Domain\Distribution\Models\Distribution;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Saving a new distribution completes the handover without any approval step. */
final class RecordDistribution
{
    public function __construct(private readonly DistributionWorkflow $workflow) {}

    public function execute(array $data, User $actor): Distribution
    {
        if (! $actor->can('distribution.create')) {
            throw new AuthorizationException;
        }
        $key = isset($data['idempotency_key']) ? strtolower($data['idempotency_key']) : null;
        unset($data['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([$actor->id, $data], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($data, $actor, $key, $fingerprint): Distribution {
                $guardEnabled = (bool) config('asset_integration.conflict_guard_enabled', false);
                if ($guardEnabled) {
                    app(AssetTransactionCoordinator::class)->acquire();
                }

                $query = Distribution::query()->where('creation_key', $key);
                if ($guardEnabled) {
                    $query->lockForUpdate();
                }
                $prior = $key === null ? null : $query->first();
                if ($prior !== null) {
                    return $this->replay($prior, $fingerprint);
                }
                if ($key !== null) {
                    $data['creation_key'] = $key;
                    $data['creation_fingerprint'] = $fingerprint;
                }

                return $this->workflow->createAndSend($data, $actor);
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ($key === null || (int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }
            $prior = Distribution::query()->where('creation_key', $key)->first();
            if ($prior === null) {
                throw $exception;
            }

            return $this->replay($prior, $fingerprint);
        }
    }

    private function replay(Distribution $distribution, string $fingerprint): Distribution
    {
        if ($distribution->creation_fingerprint === null || ! hash_equals($distribution->creation_fingerprint, $fingerprint)) {
            throw new DistributionConflict('Idempotency-Key distribusi sudah dipakai untuk permintaan berbeda.');
        }
        if ($distribution->status !== 'completed' || $distribution->sent_at === null) {
            throw new DistributionConflict('Distribusi tersimpan belum memiliki audit stok yang selesai.');
        }

        return $distribution->load(['company:id,name', 'sender:id,name', 'employee.department', 'items.item', 'items.movement', 'events']);
    }
}
