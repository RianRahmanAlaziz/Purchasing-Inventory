<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Services;

use App\Domain\Asset\Actions\AssetWorkflow;
use App\Domain\Asset\Services\AssetTransactionCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Models\StockAdjustment;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenancePartIssue;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Models\MaintenanceWorkOrderPart;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Domain\Maintenance\Queries\ResolveMaintenancePartHistory;
use App\Domain\Maintenance\Queries\ResolveMaintenanceRequestState;
use App\Domain\Maintenance\Queries\ResolveMaintenanceWorkOrderState;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Seluruh mutasi saldo HARUS melalui layanan ini. Tidak membuka API generik
 * untuk GRN masuk / distribusi keluar: transisi dokumen menjadi prasyarat.
 */
final class StockService
{
    public function __construct(private readonly InventoryLedger $ledger) {}

    /**
     * Set saldo hasil stock opname; expectedBalance melindungi dari data usang.
     * Idempotency key berlaku global untuk semua adjustment.
     */
    public function adjustTo(
        int $itemId,
        string $expectedBalance,
        string $targetBalance,
        string $reason,
        int $actorId,
        string $idempotencyKey,
        ?int $companyId = null,
    ): StockAdjustment {
        $expected = StockDecimal::parse($expectedBalance);
        $target = StockDecimal::parse($targetBalance);
        $reason = trim($reason);
        $idempotencyKey = strtolower($idempotencyKey);

        if ($reason === '') {
            throw new StockConflictException('Alasan adjustment wajib diisi.');
        }

        $fingerprint = hash('sha256', json_encode(
            [$actorId, $itemId, $expected, $target, $reason, $companyId],
            JSON_THROW_ON_ERROR,
        ));

        try {
            return DB::transaction(function () use (
                $itemId, $expected, $target, $reason, $actorId,
                $idempotencyKey, $fingerprint, $companyId,
            ): StockAdjustment {
                if (config('asset_integration.conflict_guard_enabled', false)) {
                    app(AssetTransactionCoordinator::class)->acquire();
                }
                // Cek replay di awal, tetapi tetap andalkan UNIQUE DB untuk race.
                $prior = StockAdjustment::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($prior !== null) {
                    return $this->replayOrConflict($prior, $fingerprint);
                }

                $item = Item::query()->lockForUpdate()->findOrFail($itemId);

                // Gunakan current read setelah lock agar replay tidak memakai snapshot lama.
                $prior = StockAdjustment::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()->first();

                if ($prior !== null) {
                    return $this->replayOrConflict($prior, $fingerprint);
                }

                if ($item->awaiting_first_receipt) {
                    throw new StockConflictException('Barang dari PO menunggu konfirmasi penerimaan pertama.');
                }

                $before = $this->ledger->balance($item, $companyId);

                if ($before !== $expected) {
                    throw new StockConflictException(
                        'Saldo barang berubah. Muat ulang stok sebelum adjustment.'
                    );
                }

                if ($target === $before) {
                    throw new StockConflictException('Saldo baru sama dengan saldo saat ini.');
                }

                $difference = $target - $before;
                if ($item->item_type === 'office_asset' && ($companyId === null || $target % 1000 !== 0 || $difference < 0)) {
                    throw new StockConflictException('Aset memerlukan PT dan unit utuh. Gunakan kondisi/retur aset untuk pengurangan agar identitas tetap terlacak.');
                }

                $adjustment = StockAdjustment::query()->create([
                    'item_id' => $itemId,
                    'company_id' => $companyId,
                    'adjusted_by' => $actorId,
                    'stock_before' => StockDecimal::format($before),
                    'stock_after' => StockDecimal::format($target),
                    'quantity_difference' => StockDecimal::format($difference),
                    'reason' => $reason,
                    'applied_at' => now(),
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                ]);

                $this->writeMovement(
                    $item,
                    $difference,
                    $actorId,
                    'adjustment',
                    ['stock_adjustment_id' => $adjustment->id],
                    $reason,
                    companyId: $companyId,
                );
                if ($item->item_type === 'office_asset') {
                    app(AssetWorkflow::class)->registerUnits($item, $companyId, intdiv($difference, 1000), $actorId, ['source_type' => 'stock_adjustment', 'source_id' => $adjustment->id]);
                }

                return $adjustment->load('movement');
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }

            // Unique key menang atas request paralel dengan idempotency key sama.
            $prior = StockAdjustment::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($prior === null) {
                throw $exception;
            }

            return $this->replayOrConflict($prior, $fingerprint);
        }
    }

    /**
     * HANYA dipanggil oleh transaksi konfirmasi GRN (Fase GRN).
     * Status + confirmed_at harus sudah diubah pada transaksi yang sama.
     * Mengembalikan null bila qty diterima seluruhnya rusak (net = 0).
     */
    public function receiveConfirmedGrnItem(int $grnItemId, int $actorId): ?StockMovement
    {
        return DB::transaction(function () use ($grnItemId, $actorId): ?StockMovement {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            $source = DB::table('goods_receipt_items')->where('id', $grnItemId)->first();

            if ($source === null) {
                throw new StockConflictException('Item GRN tidak ditemukan.');
            }

            $grn = DB::table('goods_receipts')->where('id', $source->goods_receipt_id)
                ->lockForUpdate()->first();

            if ($grn === null || ! in_array($grn->status, [
                'fully_received', 'partially_received', 'discrepancy',
            ], true) || $grn->confirmed_at === null) {
                throw new StockConflictException('GRN belum dikonfirmasi. Stok tidak berubah.');
            }

            $source = DB::table('goods_receipt_items')->where('id', $grnItemId)
                ->lockForUpdate()->first();
            $poItem = DB::table('purchase_order_items')
                ->where('id', $source->purchase_order_item_id)->first();

            if ($poItem === null || (int) $poItem->purchase_order_id !== (int) $grn->purchase_order_id) {
                throw new StockConflictException('Item GRN tidak sesuai dengan PO.');
            }

            $item = Item::query()->lockForUpdate()->findOrFail($poItem->item_id);
            $prior = StockMovement::query()->where('goods_receipt_item_id', $grnItemId)->first();

            if ($prior !== null) {
                return $prior; // satu GRN item hanya satu mutasi masuk
            }

            $received = StockDecimal::parse((string) $source->qty_received);
            $damaged = StockDecimal::parse((string) $source->qty_damaged);

            if ($received <= 0 || $damaged > $received) {
                throw new StockConflictException('Kuantitas GRN tidak valid.');
            }

            if ($item->item_type === 'office_asset' && ($received % 1000 !== 0 || $damaged % 1000 !== 0)) {
                throw new StockConflictException('Jumlah aset diterima/rusak harus unit utuh.');
            }
            $net = $received - $damaged;
            if ($net === 0) {
                return null;
            }

            if ($grn->company_id === null) {
                throw new StockConflictException('Pilih PT tujuan penerimaan sebelum konfirmasi GRN.');
            }
            $movement = $this->writeMovement(
                $item, $net, $actorId, 'grn_in',
                ['goods_receipt_item_id' => $grnItemId],
                'Konfirmasi GRN #'.$grn->grn_number,
                (string) $poItem->unit_price,
                companyId: (int) $grn->company_id,
            );
            if ($item->item_type === 'office_asset') {
                app(AssetWorkflow::class)->registerUnits($item, (int) $grn->company_id, intdiv($net, 1000), $actorId, ['source_type' => 'goods_receipt_item', 'source_id' => $grnItemId]);
            }

            return $movement;
        }, attempts: 3);
    }

    /**
     * HANYA dipanggil oleh transaksi pengiriman distribusi (Fase Distribusi).
     * Status sent/completed, sent_at, dan sent_by harus diset pada transaksi yang sama.
     */
    public function issueSentDistributionItem(int $distributionItemId, int $actorId): StockMovement
    {
        return DB::transaction(function () use ($distributionItemId, $actorId): StockMovement {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            $source = DB::table('distribution_items')->where('id', $distributionItemId)->first();

            if ($source === null) {
                throw new StockConflictException('Item distribusi tidak ditemukan.');
            }

            $distribution = DB::table('distributions')
                ->where('id', $source->distribution_id)->lockForUpdate()->first();

            if ($distribution === null || ! in_array($distribution->status, ['sent', 'completed'], true)
                || $distribution->sent_at === null || (int) $distribution->sent_by !== $actorId) {
                throw new StockConflictException('Distribusi belum dikirim oleh aktor ini.');
            }

            $source = DB::table('distribution_items')->where('id', $distributionItemId)
                ->lockForUpdate()->first();
            $item = Item::query()->lockForUpdate()->findOrFail($source->item_id);
            $prior = StockMovement::query()
                ->where('distribution_item_id', $distributionItemId)->first();

            if ($prior !== null) {
                return $prior;
            }

            $qty = StockDecimal::parse((string) $source->quantity);

            if ($qty <= 0) {
                throw new StockConflictException('Kuantitas distribusi harus lebih dari nol.');
            }

            if ($distribution->company_id === null) {
                throw new StockConflictException('Pilih PT asal distribusi.');
            }
            if ($item->item_type === 'office_asset') {
                app(AssetWorkflow::class)->issueDistribution(
                    $item, (int) $distribution->company_id, json_decode($source->asset_ids ?? '[]', true),
                    (string) ($distribution->recipient_name_snapshot ?? ''), $actorId, $distributionItemId,
                );
            }

            return $this->writeMovement(
                $item, -$qty, $actorId, 'distribution_out',
                ['distribution_item_id' => $distributionItemId],
                'Pengiriman distribusi #'.$distribution->distribution_number,
                companyId: (int) $distribution->company_id,
            );
        }, attempts: 3);
    }

    /**
     * Record an authorized physical handover, not a reservation or a generic
     * stock adjustment. Part/WO identity and PT are derived on the server.
     * The API caller supplies the authenticated
     * actor and an explicit current WO sequence.
     */
    public function issueMaintenancePart(
        int $partId,
        string $quantity,
        int $expectedSequence,
        string $reason,
        int $actorId,
        string $idempotencyKey,
        ?int $expectedWorkOrderId = null,
    ): array {
        return $this->transactMaintenancePart($partId, $quantity, $expectedSequence, $reason,
            $actorId, $idempotencyKey, $expectedWorkOrderId, null);
    }

    public function returnMaintenancePart(
        int $partId,
        int $originalIssueId,
        string $quantity,
        int $expectedSequence,
        string $reason,
        int $actorId,
        string $idempotencyKey,
        ?int $expectedWorkOrderId = null,
    ): array {
        if ($originalIssueId < 1) {
            throw new StockConflictException('Identitas pengeluaran asal tidak valid.');
        }

        return $this->transactMaintenancePart($partId, $quantity, $expectedSequence, $reason,
            $actorId, $idempotencyKey, $expectedWorkOrderId, $originalIssueId);
    }

    private function transactMaintenancePart(
        int $partId,
        string $quantity,
        int $expectedSequence,
        string $reason,
        int $actorId,
        string $idempotencyKey,
        ?int $expectedWorkOrderId,
        ?int $originalIssueId,
    ): array {
        $isReturn = $originalIssueId !== null;
        $ability = $isReturn ? 'returnPart' : 'issuePart';
        $kind = $isReturn ? 'return' : 'issue';
        $actor = User::query()->find($actorId);
        if ($actor === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($actor)->authorize($ability, MaintenanceWorkOrder::class);
        $qty = StockDecimal::parse($quantity);
        $reason = trim($reason);
        $key = strtolower($idempotencyKey);
        if ($qty <= 0 || $expectedSequence < 1 || $expectedSequence > 4294967295
            || $reason === '' || mb_strlen($reason) > 2000 || ! Str::isUuid($key)) {
            throw new StockConflictException('Kuantitas, urutan, alasan atau identitas pengeluaran tidak valid.');
        }
        $fingerprint = hash('sha256', json_encode([
            $isReturn ? 'maintenance-part:return:v1' : 'maintenance-part:issue:v1', $partId, $qty, $expectedSequence, $reason, $actorId,
            ...($isReturn ? [$originalIssueId] : []),
        ], JSON_THROW_ON_ERROR));

        $write = function (bool $replayOnly) use ($partId, $qty, $expectedSequence, $reason, $actorId, $key, $fingerprint, $expectedWorkOrderId, $originalIssueId, $isReturn, $ability, $kind): ?array {
            if (config('asset_integration.conflict_guard_enabled', false)) {
                app(AssetTransactionCoordinator::class)->acquire();
            }
            // Hints establish lock order only; every link is checked again
            // with current reads. Follow the existing WO action lock order,
            // then acquire part and item locks before InventoryLedger.
            $hintPart = MaintenanceWorkOrderPart::query()->find($partId);
            $hint = $hintPart === null ? null : MaintenanceWorkOrder::query()->find($hintPart->work_order_id);
            $asset = $hint === null ? null : MaintenanceAsset::query()->sharedLock()->find($hint->asset_id);
            $company = $asset === null ? null : Company::query()->sharedLock()->find($asset->company_id);
            $fresh = User::query()->lockForUpdate()->find($actorId);
            if ($fresh === null) {
                throw new AuthorizationException;
            }
            Gate::forUser($fresh)->authorize($ability, MaintenanceWorkOrder::class);
            if ($expectedWorkOrderId !== null && ($hint === null || (int) $hint->id !== $expectedWorkOrderId)) {
                abort(404);
            }
            if ($hint === null || $hint->request_id === null) {
                throw new StockConflictException('Kebutuhan spare part Work Order tidak tersedia.');
            }
            $request = MaintenanceRequest::query()->lockForUpdate()->findOrFail($hint->request_id);
            $at = CarbonImmutable::now('UTC')->startOfSecond();
            $requestState = app(ResolveMaintenanceRequestState::class)->resolve($request, $at, lockForUpdate: true);
            $wo = MaintenanceWorkOrder::query()->lockForUpdate()->findOrFail($hint->id);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, (int) $wo->company_id);
            $state = app(ResolveMaintenanceWorkOrderState::class)->resolve($wo, $at, lockForUpdate: true);
            $part = MaintenanceWorkOrderPart::query()->lockForUpdate()->findOrFail($partId);
            if ($request->source_system !== 'local' || $request->requester_id === null
                || (int) $request->requester_id !== (int) $request->recorded_by
                || (int) $part->work_order_id !== (int) $wo->id
                || (int) $wo->request_id !== (int) $request->id || $wo->work_type !== 'corrective'
                || $requestState['status'] === 'unknown' || $state['status'] === 'unknown'
                || (int) $wo->asset_id !== $requestState['reviewed_asset_id']
                || (int) $wo->company_id !== $requestState['reviewed_company_id']) {
                throw new StockConflictException('Histori Work Order atau kebutuhan spare part tidak konsisten.');
            }
            $item = Item::query()->lockForUpdate()->findOrFail($part->item_id);
            $historyResolver = app(ResolveMaintenancePartHistory::class);
            $history = $historyResolver->resolve($part, $wo, $at, lock: true);
            $limit = $history['limit'];
            $issued = $history['net'];
            $prior = MaintenancePartIssue::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if ((int) $prior->work_order_part_id !== $partId || (int) $prior->created_by !== $actorId
                    || $prior->transaction_type !== $kind
                    || ($prior->original_issue_id === null ? null : (int) $prior->original_issue_id) !== $originalIssueId
                    || $prior->reason !== $reason || StockDecimal::parse((string) $prior->quantity) !== $qty
                    || ! hash_equals($prior->fingerprint, $fingerprint)
                    || ! in_array($state['status'], ['in_progress', 'completed', 'closed'], true)) {
                    throw new StockConflictException('Identitas pengeluaran sudah digunakan atau tidak konsisten.');
                }

                return ['issue' => $prior, 'movement' => $historyResolver->movement($prior, $part, $wo, $qty, lock: true), 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            if ($requestState['status'] !== 'converted_to_work_order' || ! in_array($state['status'], $isReturn ? ['in_progress', 'completed'] : ['in_progress'], true)
                || $state['sequence_no'] !== $expectedSequence) {
                throw new StockConflictException('Status atau urutan Work Order tidak memungkinkan pengeluaran.');
            }
            if ($asset === null || ! $asset->is_active || $company === null
                || (int) $asset->id !== (int) $wo->asset_id
                || (int) $asset->company_id !== (int) $wo->company_id) {
                throw new StockConflictException('Aset atau PT Work Order tidak lagi valid.');
            }
            if (! $item->is_active || $item->awaiting_first_receipt || $item->item_type !== 'consumable'
                || (string) $item->unit !== (string) $part->unit_snapshot) {
                throw new StockConflictException('SKU atau satuan spare part tidak lagi memenuhi syarat.');
            }
            if ($isReturn) {
                $available = $history['available_by_issue'][$originalIssueId] ?? null;
                if ($available === null || $qty > $available) {
                    throw new StockConflictException('Retur tidak cocok dengan pengeluaran asal atau melebihi sisa yang dapat diretur.');
                }
                StockDecimal::add($history['returned'], $qty);
            } else {
                if ($qty > $limit - $issued) {
                    throw new StockConflictException('Kuantitas pengeluaran melebihi sisa kebutuhan spare part.');
                }
                StockDecimal::add($history['issued'], $qty);
            }

            $issue = new MaintenancePartIssue;
            $issue->forceFill([
                'work_order_part_id' => $part->id, 'transaction_type' => $kind, 'original_issue_id' => $originalIssueId,
                'quantity' => StockDecimal::format($qty), 'created_by' => $actorId, 'reason' => $reason,
                'created_at' => $at, 'idempotency_key' => $key, 'fingerprint' => $fingerprint,
            ])->save();

            // Existing InventoryLedger enforces nonnegative per-PT balance,
            // exact aggregate stock and the existing audit movement.
            $movement = $this->writeMovement($item, $isReturn ? $qty : -$qty, $actorId, $isReturn ? 'maintenance_return' : 'maintenance_out',
                ['maintenance_part_issue_id' => $issue->id], $reason, companyId: (int) $wo->company_id);

            return ['issue' => $issue->refresh(), 'movement' => $movement->refresh(), 'replayed' => false];
        };

        try {
            return DB::transaction(fn () => $write(false), attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            // A global key may be contested by another WO. Re-check the
            // exact receipt under locks; never retry an unrelated mutation.
            $result = DB::transaction(fn () => $write(true), attempts: 3);
            if ($result !== null) {
                return $result;
            }
            throw $exception;
        }
    }

    private function replayOrConflict(StockAdjustment $prior, string $fingerprint): StockAdjustment
    {
        if ($prior->request_fingerprint === null || ! hash_equals($prior->request_fingerprint, $fingerprint)) {
            throw new StockConflictException('Idempotency-Key sudah dipakai untuk permintaan berbeda.');
        }

        if (DB::transactionLevel() > 0) {
            return $prior->load(['movement' => fn ($query) => $query->lockForUpdate()]);
        }

        return $prior->load('movement');
    }

    /** Pemanggil sudah memegang lock baris items di dalam DB::transaction(). */
    private function writeMovement(
        Item $item,
        int $difference,
        int $actorId,
        string $type,
        array $sourceColumns,
        ?string $reason = null,
        ?string $lastPurchasePrice = null,
        ?int $companyId = null,
    ): StockMovement {
        $movement = $this->ledger->change($item, $companyId, $difference, $actorId, $type, $sourceColumns, $reason);
        $updates = [];
        if ($lastPurchasePrice !== null) {
            $updates['last_purchase_price'] = $lastPurchasePrice;
        }
        if ($type === 'grn_in') {
            $updates['awaiting_first_receipt'] = false;
        }
        if ($updates !== []) {
            DB::table('items')->where('id', $item->id)->update($updates);
        }

        return $movement;
    }
}
