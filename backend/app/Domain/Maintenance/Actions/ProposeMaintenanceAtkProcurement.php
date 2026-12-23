<?php

declare(strict_types=1);

namespace App\Domain\Maintenance\Actions;

use App\Domain\Category\Models\Category;
use App\Domain\Company\Models\Company;
use App\Domain\Inventory\Exceptions\StockConflictException;
use App\Domain\Inventory\Support\StockDecimal;
use App\Domain\Item\Models\Item;
use App\Domain\Maintenance\Models\MaintenanceAtkProcurementProposal;
use App\Domain\Maintenance\Queries\ResolveMaintenanceCompanyScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProposeMaintenanceAtkProcurement
{
    public const READ = RecordMaintenanceAtkCount::READ;

    public const WRITE = [...self::READ, 'maintenance.atk.procurement.propose', 'maintenance.atk.procurement.propose-all-companies'];

    public function execute(int $itemId, int $companyId, string $expectedStock, string $quantity,
        string $type, string $reason, string $key, User $actor): array
    {
        RecordMaintenanceAtkCount::authorize($actor, self::WRITE);
        $expected = StockDecimal::parse($expectedStock);
        $qty = StockDecimal::parse($quantity);
        $key = strtolower($key);
        $reason = trim($reason);
        if ($qty <= 0 || $itemId < 1 || $companyId < 1 || ! Str::isUuid($key)
            || ! in_array($type, ['monthly', 'urgent'], true)
            || mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
            throw new StockConflictException('Input usulan pengadaan ATK tidak valid.');
        }
        $actorId = (int) $actor->id;
        $hash = hash('sha256', json_encode(['atk-procurement:v1', $actorId, $itemId, $companyId,
            $expected, $qty, $type, $reason], JSON_THROW_ON_ERROR));
        $write = function (bool $replayOnly) use ($actorId, $itemId, $companyId, $expected, $qty, $type, $reason, $key, $hash): ?array {
            $fresh = User::query()->lockForUpdate()->find($actorId);
            abort_if($fresh === null, 403);
            RecordMaintenanceAtkCount::authorize($fresh, self::WRITE);
            app(ResolveMaintenanceCompanyScope::class)->requireCompany($fresh, $companyId);
            $item = Item::query()->lockForUpdate()->findOrFail($itemId);
            $prior = MaintenanceAtkProcurementProposal::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if (! hash_equals($prior->fingerprint, $hash) || (int) $prior->item_id !== $itemId
                    || (int) $prior->company_id !== $companyId || (int) $prior->proposed_by !== $actorId
                    || StockDecimal::parse($prior->stock_snapshot) !== $expected
                    || StockDecimal::parse($prior->quantity) !== $qty || $prior->proposal_type !== $type || $prior->reason !== $reason) {
                    throw new StockConflictException('Identitas usulan pengadaan sudah digunakan.');
                }

                return ['row' => $prior, 'replayed' => true];
            }
            if ($replayOnly) {
                return null;
            }
            $category = Category::query()->sharedLock()->find($item->category_id);
            $company = Company::query()->sharedLock()->find($companyId);
            if ($category === null || ! $category->is_atk || ! $category->is_active
                || ! $item->is_active || $item->awaiting_first_receipt || $item->item_type !== 'consumable'
                || $company === null || trim((string) $item->sku) === '' || trim((string) $item->unit) === ''
                || mb_strlen((string) $item->sku) > 100 || mb_strlen((string) $item->unit) > 100) {
                throw new StockConflictException('SKU ATK atau PT tidak memenuhi syarat pengadaan.');
            }
            // Match the existing company item listing: only explicit
            // inventory locations, including a recorded zero balance.
            $balance = DB::table('inventory_balances')->where('item_id', $itemId)
                ->where('company_id', $companyId)->where('location_key', $companyId)->lockForUpdate()->first();
            if ($balance === null) {
                throw new StockConflictException('SKU belum tercatat pada lokasi PT ini.');
            }
            $actual = StockDecimal::parse((string) $balance->quantity);
            $minimum = StockDecimal::parse((string) $item->minimum_stock);
            if ($actual !== $expected || $actual > $minimum) {
                throw new StockConflictException('Saldo berubah atau stok tidak lagi berada pada batas minimum.');
            }
            // This is a request for manual Purchasing review, not a stock
            // reservation, purchase order, or authorization to spend.
            $row = new MaintenanceAtkProcurementProposal;
            $row->forceFill([
                'item_id' => $itemId, 'company_id' => $companyId, 'proposed_by' => $actorId,
                'proposal_type' => $type, 'sku_snapshot' => $item->sku, 'unit_snapshot' => $item->unit,
                'stock_snapshot' => StockDecimal::format($actual), 'minimum_snapshot' => StockDecimal::format($minimum),
                'quantity' => StockDecimal::format($qty), 'reason' => $reason,
                'created_at' => CarbonImmutable::now('UTC')->startOfSecond(), 'idempotency_key' => $key, 'fingerprint' => $hash,
            ])->save();

            return ['row' => $row->refresh(), 'replayed' => false];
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

    public function receipt(MaintenanceAtkProcurementProposal $row): array
    {
        return [
            'id' => (int) $row->id, 'reference' => 'ATK-PROP-'.$row->id,
            'company_id' => (int) $row->company_id, 'item_id' => (int) $row->item_id,
            'proposed_by' => (int) $row->proposed_by, 'proposal_type' => $row->proposal_type,
            'sku' => $row->sku_snapshot, 'unit' => $row->unit_snapshot, 'stock_snapshot' => $row->stock_snapshot,
            'minimum_snapshot' => $row->minimum_snapshot, 'quantity' => $row->quantity,
            'reason' => $row->reason, 'created_at' => $row->created_at->toISOString(),
            // Partial data only. Purchasing must review current stock and
            // outstanding POs, choose supplier/prices, and submit existing PO.
            'po_line_hint' => ['item_id' => (int) $row->item_id, 'quantity' => $row->quantity,
                'notes' => 'ATK-PROP-'.$row->id],
        ];
    }
}
