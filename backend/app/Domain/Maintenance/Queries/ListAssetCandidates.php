<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Queries;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ListAssetCandidates
{
    /** Satu baris adalah satu unit fisik; company_id adalah PT penerbit PO. */
    public function paginate(?int $companyId, int $perPage = 15, ?array $allowedCompanies = null): LengthAwarePaginator
    {
        $query = DB::table('office_assets as oa')
            ->join('goods_receipt_items as gri', 'gri.id', '=', 'oa.source_id')
            ->join('goods_receipts as gr', 'gr.id', '=', 'gri.goods_receipt_id')
            ->join('purchase_orders as po', 'po.id', '=', 'gr.purchase_order_id')
            ->join('orders as o', 'o.purchase_order_id', '=', 'po.id')
            ->join('purchase_order_items as poi', function ($join): void {
                $join->on('poi.id', '=', 'gri.purchase_order_item_id')
                    ->on('poi.purchase_order_id', '=', 'po.id')
                    ->on('poi.item_id', '=', 'oa.item_id');
            })
            ->join('items as i', 'i.id', '=', 'oa.item_id')
            ->join('companies as c', 'c.id', '=', 'po.company_id')
            ->where('oa.source_type', 'goods_receipt_item')
            ->whereNotNull('gr.company_id')
            ->whereNotNull('gr.confirmed_at')
            ->whereIn('gr.status', ['fully_received', 'partially_received', 'discrepancy'])
            ->whereIn('po.status', ['sent', 'received_by_supplier'])
            ->whereIn('o.status', ['partially_received', 'completed'])
            ->whereNull('po.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('i.is_active', true)
            ->where('i.item_type', 'office_asset')
            ->where('i.is_asset_trackable', true)
            ->whereRaw('gri.qty_received > gri.qty_damaged')
            ->whereRaw('(gri.qty_received - gri.qty_damaged) = FLOOR(gri.qty_received - gri.qty_damaged)')
            ->where('oa.source_unit', '>', 0)
            ->whereRaw('oa.source_unit <= (gri.qty_received - gri.qty_damaged)')
            ->whereExists(function ($sub): void {
                $sub->selectRaw('1')->from('stock_movements as sm')
                    ->whereColumn('sm.goods_receipt_item_id', 'gri.id')
                    ->whereColumn('sm.item_id', 'oa.item_id')
                    ->whereColumn('sm.company_id', 'gr.company_id')
                    ->where('sm.movement_type', 'grn_in');
            })
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')->from('maintenance_assets as linked')
                    ->whereColumn('linked.office_asset_id', 'oa.id');
            })
            ->whereNotExists(function ($sub): void {
                $sub->selectRaw('1')->from('maintenance_assets as old')
                    ->whereColumn('old.source_goods_receipt_item_id', 'gri.id')
                    ->where(function ($where): void {
                        $where->whereNull('old.office_asset_id')
                            ->orWhereColumn('old.receipt_unit_ordinal', 'oa.source_unit');
                    });
            })
            ->select([
                'oa.id as office_asset_id', 'oa.asset_code', 'oa.source_unit',
                'oa.company_id as location_company_id', 'oa.status as inventory_status',
                'gri.id as goods_receipt_item_id', 'gr.grn_number', 'po.po_number',
                'po.company_id', 'i.id as item_id', 'i.sku', 'i.name as item_name',
                'i.unit', 'gri.qty_received', 'gri.qty_damaged',
            ]);

        if ($allowedCompanies !== null) {
            $query->whereIn('po.company_id', $allowedCompanies)->whereIn('oa.company_id', $allowedCompanies);
        }
        if ($companyId !== null) {
            $query->where('po.company_id', $companyId);
        }

        $page = $query->orderBy('oa.id')->paginate($perPage);
        $page->setCollection($page->getCollection()->map(static fn ($row): array => [
            'office_asset_id' => (int) $row->office_asset_id,
            'asset_code' => $row->asset_code,
            'receipt_unit_ordinal' => (int) $row->source_unit,
            'goods_receipt_item_id' => (int) $row->goods_receipt_item_id,
            'grn_number' => $row->grn_number,
            'po_number' => $row->po_number,
            'company_id' => (int) $row->company_id,
            'location_company_id' => (int) $row->location_company_id,
            'inventory_status' => $row->inventory_status,
            'item_id' => (int) $row->item_id,
            'sku' => $row->sku,
            'item_name' => $row->item_name,
            'unit' => $row->unit,
            'qty_received' => (string) $row->qty_received,
            'qty_damaged' => (string) $row->qty_damaged,
            'is_asset_eligible' => true,
        ]));

        return $page;
    }
}
