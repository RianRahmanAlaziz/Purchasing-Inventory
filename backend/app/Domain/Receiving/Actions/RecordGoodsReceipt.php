<?php

declare(strict_types=1);

namespace App\Domain\Receiving\Actions;

use App\Domain\Receiving\Exceptions\GoodsReceiptConflict;
use App\Domain\Receiving\Models\GoodsReceipt;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** The HTTP Save operation records the physical receipt and stock in one transaction. */
final class RecordGoodsReceipt
{
    public function __construct(private readonly SaveGoodsReceipt $save, private readonly ConfirmGoodsReceipt $confirm) {}

    public function create(array $data, User $actor): GoodsReceipt
    {
        return $this->record($data, $actor);
    }

    public function update(GoodsReceipt $receipt, array $data, User $actor): GoodsReceipt
    {
        return $this->record($data, $actor, $receipt);
    }

    private function record(array $data, User $actor, ?GoodsReceipt $receipt = null): GoodsReceipt
    {
        if (! $actor->can('grn.create')) {
            throw new AuthorizationException;
        }
        $key = isset($data['idempotency_key']) ? strtolower($data['idempotency_key']) : null;
        unset($data['idempotency_key']);
        $fingerprint = hash('sha256', json_encode([$actor->id, $receipt?->id, $data], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($data, $actor, $receipt, $key, $fingerprint): GoodsReceipt {
                $guardEnabled = (bool) config('asset_integration.conflict_guard_enabled', false);
                if ($guardEnabled) {
                    app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire();
                }
                $query = GoodsReceipt::query()->where('creation_key', $key);
                if ($guardEnabled) {
                    $query->lockForUpdate();
                }
                $prior = $key === null ? null : $query->first();
                if ($prior !== null) {
                    return $this->replay($prior, $fingerprint);
                }
                $created = $receipt === null ? $this->save->create($data, (int) $actor->id) : $this->save->update($receipt, $data);
                if ($key !== null) {
                    $created->forceFill(['creation_key' => $key, 'creation_fingerprint' => $fingerprint])->save();
                }

                return $this->confirm->execute($created, (int) $actor->id);
            }, attempts: 3);
        } catch (GoodsReceiptConflict $exception) {
            $prior = $key === null ? null : GoodsReceipt::query()->where('creation_key', $key)->first();
            if ($prior === null) {
                throw $exception;
            }

            return $this->replay($prior, $fingerprint);
        } catch (QueryException $exception) {
            if ($key === null || (int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }
            $prior = GoodsReceipt::query()->where('creation_key', $key)->first();
            if ($prior === null) {
                throw $exception;
            }

            return $this->replay($prior, $fingerprint);
        }
    }

    private function replay(GoodsReceipt $receipt, string $fingerprint): GoodsReceipt
    {
        if ($receipt->creation_fingerprint === null || ! hash_equals($receipt->creation_fingerprint, $fingerprint)) {
            throw new GoodsReceiptConflict('Idempotency-Key penerimaan sudah dipakai untuk permintaan berbeda.');
        }
        if ($receipt->confirmed_at === null) {
            throw new GoodsReceiptConflict('Penerimaan tersimpan belum memiliki audit stok yang selesai.');
        }

        return $receipt->load(['company:id,name', 'purchaseOrder', 'items.purchaseOrderItem', 'items.movement']);
    }
}
