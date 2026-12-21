<?php

declare(strict_types=1);

namespace App\Domain\Receiving\Actions;

use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Models\Item;
use App\Domain\Purchasing\Models\Order;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Services\OrderReceiptProgress;
use App\Domain\Purchasing\Services\OrderStatusSync;
use App\Domain\Receiving\Exceptions\GoodsReceiptConflict;
use App\Domain\Receiving\Models\GoodsReceipt;
use App\Domain\Receiving\Models\GoodsReceiptCorrection;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Correct the recorded quantities with an immutable audit and compensating ledger entries. */
final class CorrectGoodsReceipt
{
    public function __construct(private readonly InventoryLedger $ledger, private readonly OrderReceiptProgress $progress, private readonly OrderStatusSync $orders) {}

    /** @param array{reason: string, idempotency_key: string, items: list<array{goods_receipt_item_id: int|string, qty_received: string, qty_damaged: string, expected_qty_received: string, expected_qty_damaged: string}>} $data */
    public function execute(GoodsReceipt $receipt, array $data, User $actor): GoodsReceipt
    {
        if (! $actor->can('grn.create') || ! $actor->can('inventory.adjust')) {
            throw new AuthorizationException;
        }
        $key = strtolower($data['idempotency_key']);
        $rows = array_map(static function (array $row): array {
            $canonical = ['goods_receipt_item_id' => (int) $row['goods_receipt_item_id']];
            foreach (['qty_received', 'qty_damaged', 'expected_qty_received', 'expected_qty_damaged'] as $field) {
                $canonical[$field] = StockDecimal::format(StockDecimal::parse($row[$field]));
            }

            return $canonical;
        }, $data['items']);
        usort($rows, static fn (array $first, array $second): int => $first['goods_receipt_item_id'] <=> $second['goods_receipt_item_id']);
        $reason = trim($data['reason']);
        $fingerprint = hash('sha256', json_encode([$actor->id, $receipt->id, $reason, $rows], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($receipt, $rows, $actor, $reason, $key, $fingerprint): GoodsReceipt {
                if (config('asset_integration.conflict_guard_enabled', false)) {
                    app(\App\Domain\Asset\Services\AssetTransactionCoordinator::class)->acquire();
                }
                $po = PurchaseOrder::query()->whereKey($receipt->purchase_order_id)->lockForUpdate()->firstOrFail();
                $order = Order::query()->where('purchase_order_id', $po->id)->lockForUpdate()->first();
                $grn = GoodsReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
                $prior = GoodsReceiptCorrection::query()->where('operation_key', $key)->lockForUpdate()->first();
                if ($prior !== null) {
                    return $this->replay($prior, $fingerprint);
                }
                if (! in_array($po->status, ['sent', 'received_by_supplier'], true) || $order === null || $order->status === 'cancelled') {
                    throw new GoodsReceiptConflict('Koreksi hanya tersedia untuk penerimaan dari PO dan Order aktif.');
                }
                if ($grn->confirmed_at === null || ! in_array($grn->status, ['fully_received', 'partially_received', 'discrepancy'], true)) {
                    throw new GoodsReceiptConflict('Simpan penerimaan terlebih dahulu sebelum membuat koreksi.');
                }
                if ($grn->company_id === null) {
                    throw ValidationException::withMessages(['company_id' => ['Penerimaan lama tanpa lokasi PT memerlukan rekonsiliasi terpisah. Koreksi tidak boleh menebak lokasi stok.']]);
                }
                $lines = $grn->items()->with('purchaseOrderItem')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $items = Item::query()->whereIn('id', $lines->map(fn ($line) => $line->purchaseOrderItem->item_id))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $progress = collect($this->progress->calculate($po)['items'])->keyBy('purchase_order_item_id');
                $changes = [];
                foreach ($rows as $index => $row) {
                    $line = $lines->get($row['goods_receipt_item_id']);
                    if ($line === null) {
                        throw ValidationException::withMessages(['items' => ['Seluruh baris koreksi harus berasal dari penerimaan ini.']]);
                    }
                    $before = StockDecimal::parse((string) $line->qty_received);
                    $damagedBefore = StockDecimal::parse((string) $line->qty_damaged);
                    if ($before !== StockDecimal::parse($row['expected_qty_received']) || $damagedBefore !== StockDecimal::parse($row['expected_qty_damaged'])) {
                        throw new GoodsReceiptConflict('Jumlah penerimaan sudah berubah. Muat ulang detail sebelum mengoreksi.');
                    }
                    $received = StockDecimal::parse($row['qty_received']);
                    $damaged = StockDecimal::parse($row['qty_damaged']);
                    if ($damaged > $received) {
                        throw ValidationException::withMessages(['items.'.$index.'.qty_damaged' => ['Jumlah rusak tidak boleh melebihi jumlah diterima.']]);
                    }
                    $difference = ($received - $damaged) - ($before - $damagedBefore);
                    $item = $items->get($line->purchaseOrderItem->item_id);
                    if ($item->item_type === 'office_asset' && ($difference !== 0 || $received % 1000 !== 0 || $damaged % 1000 !== 0)) {
                        throw ValidationException::withMessages(['items.'.$index.'.qty_received' => ['Jumlah aset layak pakai tidak dapat diubah melalui koreksi GRN karena setiap unit memiliki kode dan riwayat. Gunakan proses aset terpisah; perubahan jumlah diterima/rusak hanya diizinkan bila jumlah layak pakai tetap dan unit utuh.']]);
                    }
                    // Legacy Maintenance profiles can refer to a GRN whose item is
                    // still consumable. Preserve their original physical unit quota.
                    // PO, GRN line and Item are locked before this current read.
                    if (($difference !== 0 || $received % 1000 !== 0 || $damaged % 1000 !== 0)
                        && DB::table('maintenance_assets')->where('source_goods_receipt_item_id', $line->id)
                            ->lockForUpdate()->first(['id']) !== null) {
                        throw ValidationException::withMessages(['items.'.$index.'.qty_received' => ['Penerimaan memiliki aset Maintenance terdaftar. Jumlah unit layak pakai tidak boleh berubah; rekonsiliasi aset harus dilakukan terpisah.']]);
                    }
                    $total = $progress->get($line->purchase_order_item_id);
                    if (StockDecimal::parse($total['usable_received_quantity']) + $difference > StockDecimal::parse($total['ordered_quantity'])) {
                        throw ValidationException::withMessages(['items.'.$index.'.qty_received' => ['Jumlah layak pakai setelah koreksi melebihi pesanan PO.']]);
                    }
                    if ($received !== $before || $damaged !== $damagedBefore) {
                        $changes[] = compact('line', 'item', 'before', 'damagedBefore', 'received', 'damaged', 'difference');
                    }
                }
                if ($changes === []) {
                    throw ValidationException::withMessages(['items' => ['Belum ada jumlah yang berubah untuk dikoreksi.']]);
                }
                $correction = GoodsReceiptCorrection::query()->create([
                    'goods_receipt_id' => $grn->id, 'created_by' => $actor->id, 'reason' => $reason,
                    'operation_key' => $key, 'request_fingerprint' => $fingerprint,
                    'status_before' => $grn->status, 'status_after' => $grn->status,
                    'order_status_before' => $order->status, 'order_status_after' => $order->status, 'created_at' => now(),
                ]);
                foreach ($changes as $change) {
                    $audit = $correction->items()->create([
                        'goods_receipt_item_id' => $change['line']->id,
                        'qty_received_before' => StockDecimal::format($change['before']), 'qty_damaged_before' => StockDecimal::format($change['damagedBefore']),
                        'qty_received_after' => StockDecimal::format($change['received']), 'qty_damaged_after' => StockDecimal::format($change['damaged']),
                        'quantity_change' => StockDecimal::format($change['difference']),
                    ]);
                    if ($change['difference'] !== 0) {
                        $this->ledger->change($change['item'], (int) $grn->company_id, $change['difference'], (int) $actor->id, 'grn_correction', [
                            'goods_receipt_correction_item_id' => $audit->id, 'operation_key' => 'grn-correction:'.$key.':'.$audit->id,
                        ], 'Koreksi '.$grn->grn_number.' #'.$correction->id.': '.$reason);
                        if ($change['difference'] > 0 && $change['item']->awaiting_first_receipt) {
                            $change['item']->forceFill(['awaiting_first_receipt' => false])->save();
                        }
                    }
                    $change['line']->update(['qty_received' => StockDecimal::format($change['received']), 'qty_damaged' => StockDecimal::format($change['damaged'])]);
                }
                $after = $this->progress->calculate($po);
                $hasDamage = $grn->items()->where('qty_damaged', '>', 0)->exists();
                $status = $hasDamage ? 'discrepancy' : ($after['is_fully_received'] ? 'fully_received' : 'partially_received');
                $grn->update(['status' => $status]);
                $updatedOrder = $this->orders->afterCorrection((int) $po->id, (int) $correction->id);
                $correction->update(['status_after' => $status, 'order_status_after' => $updatedOrder->status]);

                return $this->loaded($grn);
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }
            $prior = GoodsReceiptCorrection::query()->where('operation_key', $key)->first();
            if ($prior === null) {
                throw $exception;
            }

            return $this->replay($prior, $fingerprint);
        }
    }

    private function replay(GoodsReceiptCorrection $correction, string $fingerprint): GoodsReceipt
    {
        if (! hash_equals($correction->request_fingerprint, $fingerprint)) {
            throw new GoodsReceiptConflict('Idempotency-Key koreksi sudah digunakan untuk permintaan berbeda.');
        }

        return $this->loaded(GoodsReceipt::query()->findOrFail($correction->goods_receipt_id));
    }

    private function loaded(GoodsReceipt $receipt): GoodsReceipt
    {
        return $receipt->refresh()->load(['company:id,name', 'purchaseOrder', 'items.purchaseOrderItem', 'items.movement',
            'corrections.actor:id,name', 'corrections.items.movement', 'corrections.items.receiptItem.purchaseOrderItem']);
    }
}
