<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Services\OrderReceiptProgress;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Receiving permission exposes document quantities, without PO prices or approvals. */
final class ReceivingPurchaseOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = PurchaseOrder::query()->whereIn('status', ['sent', 'received_by_supplier'])
            ->whereHas('order', fn ($query) => $query->where('status', '<>', 'cancelled'))
            ->withOutstandingReceipt()->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15));

        return ApiResponse::success($page->getCollection()->map(fn ($po): array => $this->summary($po))->all(),
            meta: ['pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function show(string $purchaseOrder, OrderReceiptProgress $progress): JsonResponse
    {
        $po = PurchaseOrder::query()->whereIn('status', ['sent', 'received_by_supplier'])
            ->whereHas('order', fn ($query) => $query->where('status', '<>', 'cancelled'))->findOrFail($purchaseOrder);
        $items = $progress->calculate($po)['items'];

        return ApiResponse::success($this->summary($po) + ['items' => array_map(static fn (array $line): array => [
            'id' => $line['purchase_order_item_id'], 'item_id' => $line['item_id'],
            'sku' => $line['sku'], 'name' => $line['name'], 'unit' => $line['unit'],
            'quantity' => $line['ordered_quantity'], 'remaining_quantity' => $line['remaining_quantity'],
            'usable_received_quantity' => $line['usable_received_quantity'],
        ], $items)]);
    }

    private function summary(PurchaseOrder $po): array
    {
        return ['id' => $po->id, 'po_number' => $po->po_number, 'company_id' => $po->company_id,
            'company_name' => $po->company_snapshot['name'] ?? null, 'supplier_name_snapshot' => $po->supplier_name_snapshot,
            'status' => $po->status];
    }
}
