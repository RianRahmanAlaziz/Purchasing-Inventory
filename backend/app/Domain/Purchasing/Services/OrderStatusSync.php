<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Services;

use App\Domain\Purchasing\Enums\OrderStatus;
use App\Domain\Purchasing\Exceptions\OrderConflict;
use App\Domain\Purchasing\Models\Order;
use App\Domain\Purchasing\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;

/**
 * Panggil hanya dari transaksi konfirmasi GRN, sesudah StockService selesai.
 * Urutan lock antar-workflow: purchase_orders -> orders -> GRN/item/stock.
 * Tidak diekspos sebagai endpoint untuk mengubah status Order sesuka hati.
 */
final class OrderStatusSync
{
    public function __construct(private readonly OrderReceiptProgress $progress) {}

    public function afterConfirmedGrn(int $purchaseOrderId): Order
    {
        return $this->synchronize($purchaseOrderId);
    }

    /** An audited correction can reduce recorded progress without changing PO approval. */
    public function afterCorrection(int $purchaseOrderId, int $correctionId): Order
    {
        return $this->synchronize($purchaseOrderId, $correctionId);
    }

    private function synchronize(int $purchaseOrderId, ?int $correctionId = null): Order
    {
        return DB::transaction(function () use ($purchaseOrderId, $correctionId): Order {
            $po = PurchaseOrder::query()
                ->lockForUpdate()
                ->findOrFail($purchaseOrderId);

            if (! in_array($po->status, ['sent', 'received_by_supplier'], true)) {
                throw new OrderConflict('Penerimaan hanya boleh untuk PO Sent atau Received by Supplier.');
            }

            $order = Order::query()
                ->where('purchase_order_id', $po->getKey())
                ->lockForUpdate()
                ->first();

            if ($order === null || $order->status === OrderStatus::Cancelled->value) {
                throw new OrderConflict('Order aktif untuk PO tersebut tidak ditemukan.');
            }
            if ($correctionId !== null && ! DB::table('goods_receipt_corrections as correction')
                ->join('goods_receipts as receipt', 'receipt.id', '=', 'correction.goods_receipt_id')
                ->where('correction.id', $correctionId)->where('receipt.purchase_order_id', $purchaseOrderId)->exists()) {
                throw new OrderConflict('Perubahan progres harus memiliki audit koreksi penerimaan yang sesuai.');
            }

            $progress = $this->progress->calculate($po);

            if ($progress['confirmed_grn_count'] === 0) {
                throw new OrderConflict('Belum ada GRN yang dikonfirmasi.');
            }

            // Jangan tandai Order received/completed jika saldo masuk GRN belum diaudit.
            // Item seluruhnya rusak (net 0) memang tidak menghasilkan stock movement.
            $missingMovement = DB::table('goods_receipt_items as gri')
                ->join('goods_receipts as gr', 'gr.id', '=', 'gri.goods_receipt_id')
                ->leftJoin('stock_movements as sm', 'sm.goods_receipt_item_id', '=', 'gri.id')
                ->where('gr.purchase_order_id', $purchaseOrderId)
                ->whereNotNull('gr.confirmed_at')
                ->whereIn('gr.status', ['fully_received', 'partially_received', 'discrepancy'])
                ->whereColumn('gri.qty_received', '>', 'gri.qty_damaged')
                ->whereNull('sm.id')
                ->whereNotExists(function ($correction): void {
                    $correction->selectRaw('1')->from('goods_receipt_correction_items as corrected')
                        ->join('stock_movements as corrected_movement', 'corrected_movement.goods_receipt_correction_item_id', '=', 'corrected.id')
                        ->whereColumn('corrected.goods_receipt_item_id', 'gri.id');
                })
                ->exists();

            if ($missingMovement) {
                throw new OrderConflict('Ada penerimaan GRN tanpa audit mutasi stok.');
            }

            $target = match (true) {
                $progress['is_fully_received'] => OrderStatus::Completed,
                $progress['has_usable_receipt'] => OrderStatus::PartiallyReceived,
                $po->status === 'received_by_supplier' => OrderStatus::Confirmed,
                default => OrderStatus::Pending,
            };

            // Penerimaan biasa tidak menurunkan progres; koreksi yang diaudit boleh menghitung ulang.
            $rank = [
                OrderStatus::Pending->value => 0,
                OrderStatus::Confirmed->value => 1,
                OrderStatus::PartiallyReceived->value => 2,
                OrderStatus::Completed->value => 3,
            ];

            if (! array_key_exists($order->status, $rank)) {
                throw new OrderConflict('Status Order tidak valid.');
            }

            if ($correctionId === null && $rank[$target->value] < $rank[$order->status]) {
                throw new OrderConflict('Progres penerimaan tidak boleh menurunkan status Order.');
            }

            if ($target->value !== $order->status) {
                $updates = ['status' => $target->value];
                if ($target === OrderStatus::Completed) {
                    $updates['completed_at'] = $order->completed_at ?? now();
                } elseif ($correctionId !== null) {
                    $updates['completed_at'] = null;
                }
                $order->update($updates);
            }

            return $order->refresh();
        }, attempts: 3);
    }
}
