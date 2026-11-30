<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Actions\ReconcileInventory;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Support\StockDecimal;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CompanyInventoryController extends Controller
{
    public function companies()
    {
        return ApiResponse::success(Company::query()->orderBy('name')->get(['id', 'name'])->toArray());
    }

    public function reconcile(Request $request, ReconcileInventory $action)
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'company_id' => ['required', 'integer', 'exists:companies,id,deleted_at,NULL'],
            'quantity' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?$/D'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ], ['quantity.regex' => 'Gunakan jumlah tanpa nol di depan atau pemisah ribuan, misalnya 1 atau 1.500.']);
        try {
            return ApiResponse::success($action->execute($data, (int) $request->user()->id)->toArray());
        } catch (StockConflictException $exception) {
            return ApiResponse::error($exception->getMessage(), 409);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }

            return ApiResponse::error('Kunci rekonsiliasi sudah digunakan.', 409);
        }
    }

    public function overview(Request $request)
    {
        $data = $request->validate([
            'company_id' => ['sometimes', 'integer', 'exists:companies,id'],
            'summary_only' => ['sometimes', 'boolean'],
        ]);
        $companyId = $data['company_id'] ?? null;
        $summaryOnly = $request->boolean('summary_only');
        $balanceQuery = DB::table('inventory_balances as b')->join('items as i', 'i.id', '=', 'b.item_id')
            ->when($companyId, fn ($q) => $q->where('b.company_id', $companyId))
            ->where('i.awaiting_first_receipt', false);
        $counts = null;

        if ($summaryOnly) {
            // Hitung jenis barang unik, bukan jumlah baris saldo per PT.
            $summary = (clone $balanceQuery)->selectRaw(<<<'SQL'
                COALESCE(SUM(b.quantity), 0) AS available_quantity,
                COUNT(DISTINCT CASE WHEN b.company_id IS NOT NULL AND b.quantity > 0 THEN b.item_id END) AS available_items,
                COUNT(DISTINCT CASE WHEN b.company_id IS NOT NULL AND i.is_active = 1 AND b.quantity <= i.minimum_stock THEN b.item_id END) AS low_items,
                COUNT(DISTINCT CASE WHEN b.company_id IS NULL AND b.quantity > 0 THEN b.item_id END) AS unallocated_items
                SQL)->first();
            $available = StockDecimal::format(StockDecimal::parse((string) $summary->available_quantity));
            $counts = [
                'available' => (int) $summary->available_items,
                'low' => (int) $summary->low_items,
                'unallocated' => (int) $summary->unallocated_items,
            ];
            $balances = collect();
        } else {
            $balances = (clone $balanceQuery)
                ->leftJoin('companies as c', 'c.id', '=', 'b.company_id')
                ->select('b.item_id', 'i.name as item_name', 'i.unit', 'b.company_id', 'c.name as company_name', 'b.quantity', 'i.minimum_stock', 'i.is_active')->get();
            $available = StockDecimal::format($balances->reduce(fn (int $sum, $row): int => $sum + StockDecimal::parse((string) $row->quantity), 0));
        }

        $assets = DB::table('office_assets')->when($companyId, fn ($q) => $q->where('company_id', $companyId));
        $transit = DB::table('inventory_transfer_items as l')->join('inventory_transfers as t', 't.id', '=', 'l.inventory_transfer_id')
            ->where('t.status', 'sent')->when($companyId, fn ($q) => $q->where(function ($q) use ($companyId): void {
                $q->where('t.from_company_id', $companyId)->orWhere('t.to_company_id', $companyId);
            }))->sum('l.quantity');

        $assetCounts = (clone $assets)->selectRaw(<<<'SQL'
            COUNT(CASE WHEN status = 'available' THEN 1 END) AS available_units,
            COUNT(CASE WHEN status = 'in_use' THEN 1 END) AS used_units,
            COUNT(CASE WHEN status = 'damaged' THEN 1 END) AS damaged_units
            SQL)->first();
        $usedAssets = (int) $assetCounts->used_units;
        $damagedAssets = (int) $assetCounts->damaged_units;
        $controlledTransit = $companyId === null ? $transit : DB::table('inventory_transfer_items as l')
            ->join('inventory_transfers as t', 't.id', '=', 'l.inventory_transfer_id')
            ->where('t.status', 'sent')->where('t.from_company_id', $companyId)->sum('l.quantity');
        $controlled = StockDecimal::parse($available) + StockDecimal::parse((string) $controlledTransit) + ($usedAssets + $damagedAssets) * 1000;

        return ApiResponse::success([
            'balances' => $balances->all(),
            ...($summaryOnly ? ['summary_only' => true, 'counts' => $counts] : []),
            'totals' => ['available' => $available, 'in_transit' => (string) $transit,
                'assets_available' => (int) $assetCounts->available_units,
                'assets_in_use' => $usedAssets, 'assets_damaged' => $damagedAssets,
                'controlled_quantity' => StockDecimal::format($controlled),
                'unallocated' => (string) DB::table('inventory_balances')->whereNull('company_id')->sum('quantity')],
            'low_stock' => $balances->filter(fn ($b) => $b->is_active && StockDecimal::parse((string) $b->quantity) <= StockDecimal::parse((string) $b->minimum_stock))->values()->all(),
        ]);
    }
}
